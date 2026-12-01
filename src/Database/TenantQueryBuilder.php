<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Database;

use Closure;
use Illuminate\Database\Query\Builder;
use UbayedTanvir\LaravelTenancy\Exceptions\UnsupportedTenantQuery;

/**
 * Base query builder for tenant-scoped models.
 *
 * Every Eloquent write ends here, including the ones Laravel runs without
 * global scopes (forceDelete, updateOrInsert, updateFrom, and writes after
 * withoutGlobalScopes or on toBase/getQuery). Before such a write runs,
 * the tenant predicate is checked: if it is missing, or not the last
 * condition, it is added as `(conditions) AND tenant = ?` on a copy of
 * the query, so the decision never sticks to a reused builder.
 *
 * @internal
 */
final class TenantQueryBuilder extends Builder
{
    /**
     * @var class-string|null
     */
    private ?string $tenantModel = null;

    private ?string $tenantColumn = null;

    /**
     * A tenant chosen explicitly: forTenant(), or the owner of a model
     * instance being saved, reloaded or deleted.
     */
    private int|string|null $boundTenant = null;

    /**
     * Set by acrossTenants(): an explicit opt-out.
     */
    private bool $tenancyRemoved = false;

    /**
     * Set on the copy a write runs on, so nested calls do not re-check.
     */
    private bool $tenantWriteChecked = false;

    /**
     * @param  class-string  $model
     */
    public function forTenantModel(string $model, string $column): self
    {
        $this->tenantModel = $model;
        $this->tenantColumn = $column;

        return $this;
    }

    public function bindToTenant(int|string $tenant): self
    {
        $this->boundTenant = $tenant;
        $this->tenancyRemoved = false;

        return $this;
    }

    public function removeTenancy(): self
    {
        $this->boundTenant = null;
        $this->tenancyRemoved = true;

        return $this;
    }

    /**
     * The tenant this query must be constrained to, or null when it runs
     * unconstrained.
     */
    public function constraintTenant(): int|string|null
    {
        if ($this->boundTenant !== null) {
            return $this->boundTenant;
        }

        if ($this->tenancyRemoved || $this->tenantModel === null) {
            return null;
        }

        return TenantScope::tenantFor($this->tenantModel);
    }

    /**
     * Group the existing conditions and append the tenant predicate.
     */
    public function constrainToTenant(int|string $tenant): void
    {
        if ($this->tenantColumn === null) {
            return;
        }

        TenantWheres::constrain($this, $this->tenantColumn, $tenant);

        $predicate = array_pop($this->wheres);

        if (\is_array($predicate)) {
            $predicate['tenancy'] = true;
        }

        $this->wheres[] = $predicate;
    }

    /**
     * Runs before every select, exists check and write.
     *
     * A query that was scoped to a tenant is checked again here: if a
     * condition was added after the tenant predicate (an orWhere on
     * toBase(), or a scope registered on one query), or the query was
     * built for another tenant, the predicate is re-applied for the
     * current tenant. Queries that were never scoped (getQuery(),
     * withoutGlobalScopes(), acrossTenants()) are left as they are.
     */
    public function applyBeforeQueryCallbacks(): void // @pest-ignore-type
    {
        parent::applyBeforeQueryCallbacks();

        if ($this->tenantWriteChecked || ! self::hasTenantPredicate($this->wheres)) {
            return;
        }

        $tenant = $this->constraintTenant();

        if ($tenant !== null && ! $this->endsWithTenantPredicate($tenant)) {
            $this->constrainToTenant($tenant);
        }
    }

    /**
     * @param  array<array-key, mixed>  $wheres
     */
    private static function hasTenantPredicate(array $wheres): bool
    {
        foreach ($wheres as $where) {
            if (! \is_array($where)) {
                continue;
            }

            if (($where['tenancy'] ?? false) === true) {
                return true;
            }

            // Only this query's own groups: a subquery's marker belongs to another model.
            if (($where['type'] ?? null) === 'Nested'
                && ($where['query'] ?? null) instanceof Builder
                && self::hasTenantPredicate($where['query']->wheres)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return int
     */
    public function update(array $values) // @pest-ignore-type
    {
        return $this->asTenantWrite(fn (self $query): int => $query->runUpdate($values));
    }

    /**
     * @param  array<string, mixed>  $values
     * @return int
     */
    public function updateFrom(array $values) // @pest-ignore-type
    {
        return $this->asTenantWrite(fn (self $query): int => $query->runUpdateFrom($values));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|callable  $values
     * @return bool
     */
    public function updateOrInsert(array $attributes, array|callable $values = []) // @pest-ignore-type
    {
        return $this->asTenantWrite(fn (self $query): bool => $query->runUpdateOrInsert($attributes, $values));
    }

    /**
     * @param  mixed  $id
     * @return int
     */
    public function delete($id = null) // @pest-ignore-type
    {
        return $this->asTenantWrite(fn (self $query): int => $query->runDelete($id));
    }

    /**
     * Truncate cannot be limited to one tenant, so it is refused while a
     * tenant constraint would apply.
     */
    public function truncate(): void // @pest-ignore-type
    {
        if ($this->tenantModel !== null && $this->constraintTenant() !== null) {
            throw UnsupportedTenantQuery::truncate($this->tenantModel);
        }

        parent::truncate();
    }

    /**
     * Run the write on a copy that carries a valid tenant predicate.
     *
     * @template TResult
     *
     * @param  Closure(self): TResult  $write
     * @return TResult
     */
    private function asTenantWrite(Closure $write): mixed
    {
        if ($this->tenantWriteChecked || $this->tenantModel === null) {
            return $write($this);
        }

        $query = clone $this;
        $query->tenantWriteChecked = true;

        $tenant = $query->constraintTenant();

        if ($tenant !== null && ! $query->endsWithTenantPredicate($tenant)) {
            $query->constrainToTenant($tenant);
        }

        return $write($query);
    }

    private function endsWithTenantPredicate(int|string $tenant): bool
    {
        $last = $this->wheres === [] ? null : $this->wheres[array_key_last($this->wheres)];

        return \is_array($last)
            && ($last['tenancy'] ?? false) === true
            && ($last['boolean'] ?? null) === 'and'
            && \is_scalar($last['value'] ?? null)
            && (string) $last['value'] === (string) $tenant;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function runUpdate(array $values): int
    {
        return parent::update($values);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function runUpdateFrom(array $values): int
    {
        return parent::updateFrom($values);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|callable  $values
     */
    private function runUpdateOrInsert(array $attributes, array|callable $values): bool
    {
        return parent::updateOrInsert($attributes, $values);
    }

    private function runDelete(mixed $id): int
    {
        return parent::delete($id);
    }
}
