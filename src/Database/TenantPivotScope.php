<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Database;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Constrains a tenant pivot relation query to the current tenant's pivot
 * rows, grouped so an orWhere on the relation cannot escape it.
 *
 * @implements Scope<Model>
 *
 * @internal
 */
final readonly class TenantPivotScope implements Scope
{
    /**
     * @param  class-string  $pivot
     */
    public function __construct(
        private string $column,
        private string $pivot,
    ) {}

    public function apply(Builder $builder, Model $model): void
    {
        $query = $builder->getQuery();

        TenantWheres::group($query);

        $query->where(new TenantConstraint($this->column, $this->pivot));
    }
}
