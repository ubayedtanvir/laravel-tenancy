<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Database;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use UbayedTanvir\LaravelTenancy\Exceptions\TenantContextMissing;
use UbayedTanvir\LaravelTenancy\Exceptions\UnsupportedTenantQuery;
use UbayedTanvir\LaravelTenancy\TenancyManager;

/**
 * @template TModel of Model
 *
 * @implements Scope<TModel>
 *
 * @internal
 */
final class TenantScope implements Scope
{
    /**
     * Added after every other scope on the model, as `(conditions) AND
     * tenant = ?`, so an OR in raw SQL or in another scope cannot widen it.
     *
     * @param  Builder<covariant TModel>  $builder
     * @param  TModel  $model
     *
     * @throws UnsupportedTenantQuery when the model replaced the base query builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $query = $builder->getQuery();

        if (! $query instanceof TenantQueryBuilder) {
            throw UnsupportedTenantQuery::baseBuilder($model::class, $query::class);
        }

        // Laravel aliases a self-relation's table after its query is built,
        // so the column is qualified again with the table in use now.
        $query->forTenantModel($model::class, $model->qualifyColumn(
            resolve(TenancyManager::class)->foreignKeyFor($model),
        ));

        $tenant = $query->constraintTenant();

        if ($tenant !== null) {
            $query->constrainToTenant($tenant);
        }
    }

    /**
     * The tenant a query must be constrained to, or null when it runs
     * unconstrained: inside crossTenant(), or in lenient mode with no tenant.
     *
     * @param  string  $subject  the model class, or the table a validation rule checks
     *
     * @throws TenantContextMissing in strict mode with no tenant bound
     */
    public static function tenantFor(string $subject): int|string|null
    {
        $tenancyManager = resolve(TenancyManager::class);

        if ($tenancyManager->crossTenantEnabled()) {
            return null;
        }

        if (! $tenancyManager->initialized()) {
            if ($tenancyManager->strictModeEnabled()) {
                throw TenantContextMissing::forModel($subject);
            }

            // Lenient mode is a migration aid, not an operating mode.
            LenientModeWarning::emitOnce($subject);

            return null;
        }

        return $tenancyManager->idOrFail();
    }
}
