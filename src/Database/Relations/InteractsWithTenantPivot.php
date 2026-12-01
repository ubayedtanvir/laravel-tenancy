<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Database\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Query\Builder as QueryBuilder;
use ReflectionClass;
use ReflectionObject;
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;
use UbayedTanvir\LaravelTenancy\Database\TenantConstraint;
use UbayedTanvir\LaravelTenancy\Database\TenantPivotScope;
use UbayedTanvir\LaravelTenancy\Database\TenantWheres;
use UbayedTanvir\LaravelTenancy\Exceptions\UnsupportedTenantQuery;
use UbayedTanvir\LaravelTenancy\TenancyManager;

/**
 * Scopes a many-to-many relation to the current tenant's pivot rows.
 *
 * Every pivot read (the relation, eager loads, whereHas, withCount and
 * the reads behind sync, toggle, detach and updateExistingPivot) gets a
 * tenant predicate that is resolved when the query runs and grouped
 * after any OR. Pivot writes go through the pivot model, which binds
 * each save and delete to the row's own tenant.
 *
 * @internal
 */
trait InteractsWithTenantPivot
{
    private ?string $addedTenantPivotColumn = null;

    /**
     * Copy a relation built by Laravel into this tenant-aware class, so
     * Laravel's own key and table resolution is reused unchanged.
     *
     * @param  BelongsToMany<*, *, *, *>  $relation
     */
    public static function fromRelation(BelongsToMany $relation): static
    {
        // Only Laravel's own classes are copied: an app subclass may carry
        // state or behaviour this class would silently drop.
        if (! \in_array($relation::class, [BelongsToMany::class, MorphToMany::class], strict: true)) {
            throw UnsupportedTenantQuery::relation($relation::class);
        }

        $instance = new ReflectionClass(static::class)->newInstanceWithoutConstructor();

        foreach (new ReflectionObject($relation)->getProperties() as $property) {
            if (! $property->isStatic() && $property->isInitialized($relation)) {
                $property->setValue($instance, $property->getValue($relation));
            }
        }

        return $instance->scopeToTenantPivot();
    }

    public function newPivotQuery(): QueryBuilder
    {
        $query = parent::newPivotQuery();

        TenantWheres::group($query);

        return $query->where(new TenantConstraint($this->qualifiedTenantPivotColumn(), $this->using));
    }

    /** {@inheritDoc} */
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        return parent::getRelationExistenceQuery($query, $parentQuery, $columns)
            ->withGlobalScope(TenantPivotScope::class, $this->tenantPivotScope());
    }

    /**
     * @return class-string<Pivot>
     */
    abstract protected function defaultTenantPivot(): string;

    /**
     * @return $this
     */
    protected function scopeToTenantPivot(): static
    {
        // Without a pivot model, Laravel hydrates plain pivots whose save()
        // would not be bound to a tenant.
        if (! \is_string($this->using) || $this->using === '') {
            parent::using($this->defaultTenantPivot());
        }

        if (! is_subclass_of($this->using, Pivot::class)
            || ! isset(class_uses_recursive($this->using)[BelongsToTenant::class])
        ) {
            throw UnsupportedTenantQuery::pivotModel($this->using);
        }

        // Hydrated pivots must carry their tenant so a later save or delete
        // is bound to it, even inside crossTenant().
        $column = $this->tenantPivotColumn();

        if ($this->addedTenantPivotColumn !== null && $this->addedTenantPivotColumn !== $column) {
            $added = $this->addedTenantPivotColumn;
            $this->pivotColumns = array_values(array_filter(
                $this->pivotColumns,
                static fn (mixed $pivotColumn): bool => $pivotColumn !== $added,
            ));
            $this->addedTenantPivotColumn = null;
        }

        if (! \in_array($column, $this->pivotColumns, strict: true)) {
            $this->pivotColumns[] = $column;
            $this->addedTenantPivotColumn = $column;
        }

        $this->query->withGlobalScope(TenantPivotScope::class, $this->tenantPivotScope());

        return $this;
    }

    private function tenantPivotScope(): TenantPivotScope
    {
        return new TenantPivotScope($this->qualifiedTenantPivotColumn(), $this->using);
    }

    private function tenantPivotColumn(): string
    {
        return resolve(TenancyManager::class)->foreignKeyFor(new $this->using);
    }

    private function qualifiedTenantPivotColumn(): string
    {
        $column = $this->tenantPivotColumn();

        return str_contains($column, '.') ? $column : $this->table.'.'.$column;
    }
}
