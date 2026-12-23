<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Concerns;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Concerns\AsPivot;
use Illuminate\Events\NullDispatcher;
use LogicException;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;
use UbayedTanvir\LaravelTenancy\Database\TenantQueryBuilder;
use UbayedTanvir\LaravelTenancy\Database\TenantScope;
use UbayedTanvir\LaravelTenancy\Events\CrossTenantAccessGranted;
use UbayedTanvir\LaravelTenancy\Exceptions\CrossTenantWriteDenied;
use UbayedTanvir\LaravelTenancy\Exceptions\TenantContextMissing;
use UbayedTanvir\LaravelTenancy\Exceptions\TenantOwnershipImmutable;
use UbayedTanvir\LaravelTenancy\Exceptions\UnsupportedTenantQuery;
use UbayedTanvir\LaravelTenancy\TenancyManager;

/**
 * Scopes reads, stamps writes, and seals the tenant key.
 *
 * @mixin Model
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        // Registered once the model has booted, so it runs after the model's
        // own scopes (booted(), #[ScopedBy]) and can group what they add.
        static::whenBooted(static fn (): mixed => static::addGlobalScope(new TenantScope));

        static::creating(static fn (Model $model) => self::guardTenantOnCreate($model));

        static::updating(function (Model $model): void {
            $tenancyManager = resolve(TenancyManager::class);

            if ($model->isDirty($tenancyManager->foreignKeyFor($model))
                && ! $tenancyManager->crossTenantEnabled()
            ) {
                throw TenantOwnershipImmutable::forModel($model);
            }
        });
    }

    /**
     * Stamp the current tenant on a new model, or refuse another tenant.
     */
    private static function guardTenantOnCreate(Model $model): void
    {
        $tenancyManager = resolve(TenancyManager::class);
        $column = $tenancyManager->foreignKeyFor($model);

        if ($tenancyManager->crossTenantEnabled()) {
            if ($model->getAttribute($column) === null) {
                throw TenantContextMissing::forModel($model::class);
            }

            return;
        }

        if (! $tenancyManager->initialized()) {
            if (! $tenancyManager->strictModeEnabled()) {
                return;
            }

            throw TenantContextMissing::forModel($model::class);
        }

        $current = $tenancyManager->idOrFail();
        $assigned = $model->getAttribute($column);

        if ($assigned === null) {
            $model->setAttribute($column, $current);

            return;
        }

        // A key may arrive as int from the model and string from a request;
        // compare as strings so a legitimate write is never rejected.
        if (\is_scalar($assigned) && (string) $assigned !== (string) $current) {
            throw CrossTenantWriteDenied::forModel($model, (string) $assigned, (string) $current);
        }
    }

    /**
     * Quiet saves (saveQuietly(), createQuietly(), withoutEvents()) skip the
     * creating event, so the tenant is stamped here for them.
     *
     * @param  Builder<static>  $query
     * @return bool
     */
    protected function performInsert(Builder $query)
    {
        $dispatcher = static::getEventDispatcher();

        if ($dispatcher === null || $dispatcher instanceof NullDispatcher) {
            self::guardTenantOnCreate($this);
        }

        return parent::performInsert($query);
    }

    /**
     * Guard the tenant foreign key against mass assignment.
     */
    public function initializeBelongsToTenant(): void
    {
        // Laravel reads #[Guarded] and #[Unguarded] only while the model has
        // its default guards, so read them before adding the column.
        $this->initializeGuardsAttributes();

        // Laravel also accepts `$guarded = false`.
        $this->guarded = \is_array($this->guarded) ? $this->guarded : [];

        // ['*'] already guards the column. Adding to it would leave every
        // other column mass assignable.
        if (! \in_array('*', $this->guarded, strict: true)) {
            $this->mergeGuarded([$this->getTenantForeignKey()]);
        }
    }

    public function getTenantForeignKey(): string
    {
        if (property_exists($this, 'tenantForeignKey')
            && \is_string($this->tenantForeignKey)
            && $this->tenantForeignKey !== ''
        ) {
            return $this->tenantForeignKey;
        }

        return resolve(TenancyManager::class)->foreignKey();
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function tenant(): BelongsTo
    {
        /** @var class-string<Model> $model */
        $model = config('tenancy.tenant.model');

        return $this->belongsTo($model, $this->getTenantForeignKey());
    }

    /**
     * The base query builder checks the tenant constraint before every
     * write, including writes Laravel runs without global scopes.
     */
    protected function newBaseQueryBuilder(): TenantQueryBuilder
    {
        $connection = $this->getConnection();

        return new TenantQueryBuilder(
            $connection,
            $connection->getQueryGrammar(),
            $connection->getPostProcessor(),
        )->forTenantModel(static::class, $this->qualifyColumn($this->getTenantForeignKey()));
    }

    /**
     * Bind instance updates and deletes to the row's own tenant.
     */
    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);

        $this->bindToOwnTenant($query);

        return $query;
    }

    /**
     * Bind fresh(), refresh() and composite pivot saves to the row's own
     * tenant (Laravel builds a pivot's save keys from its select keys).
     */
    protected function setKeysForSelectQuery($query)
    {
        parent::setKeysForSelectQuery($query);

        $this->bindToOwnTenant($query);

        return $query;
    }

    /**
     * Bind a composite-keyed pivot's delete to the row's own tenant. Only
     * pivots (AsPivot) define and call this method.
     *
     * @return Builder<static>
     */
    protected function getDeleteQuery()
    {
        // @phpstan-ignore staticMethod.notFound (defined by AsPivot, the only caller)
        $query = parent::getDeleteQuery();

        throw_unless($query instanceof Builder, LogicException::class, 'Only pivot models build a delete query.');

        $this->bindToOwnTenant($query);

        return $query;
    }

    /**
     * A pivot without an id is identified only by its two keys, and the
     * same pair can exist in every tenant, so it must also be identified
     * by its tenant. An id-keyed row is already unique, but is bound too
     * so an instance write never depends on the current tenant.
     *
     * @param  Builder<covariant Model>  $query
     */
    private function bindToOwnTenant(Builder $query): void
    {
        $owner = $this->getRawOriginal($this->getTenantForeignKey());

        if (\is_int($owner) || (\is_string($owner) && $owner !== '')) {
            $this->bindQueryToTenant($query, $owner);

            return;
        }

        if (! $this->hasCompositeKey()) {
            return;
        }

        if (resolve(TenancyManager::class)->crossTenantEnabled()) {
            throw UnsupportedTenantQuery::unknownPivotOwner(static::class);
        }

        $tenant = TenantScope::tenantFor(static::class);

        if ($tenant !== null) {
            $this->bindQueryToTenant($query, $tenant);
        }
    }

    /**
     * @param  Builder<covariant Model>  $query
     */
    private function bindQueryToTenant(Builder $query, int|string $tenant): void
    {
        $base = $query->getQuery();

        if ($base instanceof TenantQueryBuilder) {
            $base->bindToTenant($tenant);
        }

        $query->withGlobalScope(TenantScope::class, new TenantScope);
    }

    private function hasCompositeKey(): bool
    {
        return isset(class_uses_recursive($this)[AsPivot::class])
            && ! isset($this->attributes[$this->getKeyName()]);
    }

    /**
     * Query every tenant's rows on purpose, for reads and writes.
     *
     * @param  Builder<Model>  $builder
     * @return Builder<Model>
     */
    #[Scope]
    protected function acrossTenants(Builder $builder): Builder
    {
        $query = $builder->getQuery();

        if ($query instanceof TenantQueryBuilder) {
            $query->removeTenancy();
        }

        event(new CrossTenantAccessGranted(resolve(TenancyManager::class)->current(), static::class));

        return $builder->withoutGlobalScope(TenantScope::class);
    }

    /**
     * @param  Builder<Model>  $builder
     * @return Builder<Model>
     */
    #[Scope]
    protected function forTenant(Builder $builder, IsTenant|int|string $tenant): Builder
    {
        $key = $tenant instanceof IsTenant ? $tenant->getKey() : $tenant;

        if (! \is_int($key) && ! \is_string($key)) {
            throw TenantContextMissing::forModel(static::class);
        }

        $tenancyManager = resolve(TenancyManager::class);

        if (! $tenancyManager->is($key)) {
            event(new CrossTenantAccessGranted($tenancyManager->current(), static::class, $key));
        }

        $this->bindQueryToTenant($builder, $key);

        return $builder;
    }
}
