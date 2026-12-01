<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Exceptions;

final class UnsupportedTenantQuery extends TenancyException
{
    /**
     * @param  class-string  $model
     * @param  class-string  $builder
     */
    public static function baseBuilder(string $model, string $builder): self
    {
        return new self(\sprintf(
            'Model [%s] replaces the base query builder with [%s], so its queries '.
            'cannot be constrained to a tenant. Remove the newBaseQueryBuilder() '.
            'override from the model.',
            $model,
            $builder,
        ));
    }

    /**
     * @param  class-string  $model
     */
    public static function truncate(string $model): self
    {
        return new self(\sprintf(
            'Model [%s] cannot be truncated while a tenant is bound, because truncate '.
            "removes every tenant's rows. Delete the tenant's rows instead, or ".
            'truncate deliberately with ->acrossTenants() or Tenancy::crossTenant(...).',
            $model,
        ));
    }

    /**
     * @param  class-string  $model
     */
    public static function unknownPivotOwner(string $model): self
    {
        return new self(\sprintf(
            'Pivot [%s] has no tenant column loaded, so its row cannot be identified '.
            'inside Tenancy::crossTenant(...). Load it through a belongsToManyInTenant() or '.
            'morphToManyInTenant() relation, or select its tenant column.',
            $model,
        ));
    }

    public static function relation(string $relation): self
    {
        return new self(\sprintf(
            "Tenant pivot relations are built from Laravel's BelongsToMany and MorphToMany only, ".
            'not [%s]. Keep newBelongsToMany() and newMorphToMany() returning the framework classes.',
            $relation,
        ));
    }

    public static function pivotModel(string $pivot): self
    {
        return new self(\sprintf(
            'The pivot model [%s] of a tenant pivot relation must extend Pivot or '.
            'MorphPivot and use the BelongsToTenant trait.',
            $pivot,
        ));
    }

    /**
     * @param  class-string  $model
     */
    public static function mixedInsertColumns(string $model): self
    {
        return new self(\sprintf(
            'Every row inserted into [%s] must have the same columns. Laravel binds '.
            "each row to the first row's columns by position, so a row with other ".
            'columns could be written to another tenant.',
            $model,
        ));
    }

    /**
     * @param  class-string  $model
     */
    public static function subqueryInsert(string $model): self
    {
        return new self(\sprintf(
            'Rows inserted into [%s] from a subquery cannot be checked against the '.
            'current tenant. Insert the rows as arrays, or insert deliberately with '.
            '->acrossTenants() or Tenancy::crossTenant(...).',
            $model,
        ));
    }

    /**
     * @param  class-string  $model
     * @param  class-string  $grammar
     */
    public static function upsertGrammar(string $model, string $grammar): self
    {
        return new self(\sprintf(
            'Upserts on [%s] cannot be limited to the current tenant with the [%s] '.
            'grammar. Use insert() and update(), or upsert deliberately with '.
            '->acrossTenants() or Tenancy::crossTenant(...).',
            $model,
            $grammar,
        ));
    }
}
