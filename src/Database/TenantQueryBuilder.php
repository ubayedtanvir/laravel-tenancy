<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Database;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use UbayedTanvir\LaravelTenancy\Exceptions\CrossTenantWriteDenied;
use UbayedTanvir\LaravelTenancy\Exceptions\TenantOwnershipImmutable;
use UbayedTanvir\LaravelTenancy\Exceptions\UnsupportedTenantQuery;
use UbayedTanvir\LaravelTenancy\TenancyManager;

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
 * Inserted rows are stamped with the tenant, an upsert only updates the
 * tenant's own rows, and an update cannot move rows to another tenant.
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
     * @param  array<array-key, mixed>  $values
     * @return bool
     */
    public function insert(array $values) // @pest-ignore-type
    {
        return parent::insert($this->stampRows($values));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return int
     */
    public function insertOrIgnore(array $values) // @pest-ignore-type
    {
        return parent::insertOrIgnore($this->stampRows($values));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  non-empty-array<non-empty-string>  $returning
     * @param  non-empty-string|non-empty-array<non-empty-string>|null  $uniqueBy
     * @return Collection<int, mixed>
     */
    public function insertOrIgnoreReturning(array $values, array $returning = ['*'], array|string|null $uniqueBy = null) // @pest-ignore-type
    {
        return parent::insertOrIgnoreReturning($this->stampRows($values), $returning, $uniqueBy);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  string|null  $sequence
     * @return int
     */
    public function insertGetId(array $values, $sequence = null) // @pest-ignore-type
    {
        $tenant = $this->writeTenant();

        return parent::insertGetId($tenant === null ? $values : $this->stampRow($values, $tenant), $sequence);
    }

    /**
     * The rows come from a subquery, so their tenant cannot be checked.
     *
     * @param  array<array-key, string>  $columns
     * @param  Closure|Builder|\Illuminate\Database\Eloquent\Builder<*>|string  $query
     * @return int
     */
    public function insertUsing(array $columns, $query) // @pest-ignore-type
    {
        $this->refuseSubqueryInsert();

        return parent::insertUsing($columns, $query);
    }

    /**
     * @param  array<array-key, string>  $columns
     * @param  Closure|Builder|\Illuminate\Database\Eloquent\Builder<*>|string  $query
     * @return int
     */
    public function insertOrIgnoreUsing(array $columns, $query) // @pest-ignore-type
    {
        $this->refuseSubqueryInsert();

        return parent::insertOrIgnoreUsing($columns, $query);
    }

    /**
     * Stamp the rows like insert(), and update a conflicting row only when
     * it belongs to the tenant: every column in the update clause becomes
     * `CASE WHEN tenant = ? THEN new value ELSE current value END`, so a
     * row of another tenant that shares a unique key is left unchanged.
     *
     * @param  array<array-key, mixed>  $values
     * @param  non-empty-array<int, non-empty-string>|non-empty-string  $uniqueBy
     * @param  array<array-key, mixed>|null  $update
     * @return int
     */
    public function upsert(array $values, array|string $uniqueBy, ?array $update = null) // @pest-ignore-type
    {
        $tenant = $this->writeTenant();

        if ($tenant === null || $values === [] || $update === []) {
            return parent::upsert($tenant === null ? $values : $this->stampRows($values), $uniqueBy, $update);
        }

        $values = $this->stampRows($values);

        $first = $values[array_key_first($values)];

        $update ??= \is_array($first) ? array_keys($first) : [];

        [$columns, $updateBindings] = $this->tenantOnlyUpdate($update, $tenant);

        $this->applyBeforeQueryCallbacks();

        return $this->connection->affectingStatement(
            $this->grammar->compileUpsert($this, $values, (array) $uniqueBy, $columns),
            $this->cleanBindings([...Arr::flatten($values, 1), ...$updateBindings]),
        );
    }

    /**
     * @param  array<string, mixed>  $values
     * @return int
     */
    public function update(array $values) // @pest-ignore-type
    {
        $this->guardTenantColumn($values);

        return $this->asTenantWrite(fn (self $query): int => $query->runUpdate($values));
    }

    /**
     * @param  array<string, mixed>  $values
     * @return int
     */
    public function updateFrom(array $values) // @pest-ignore-type
    {
        $this->guardTenantColumn($values);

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

    /**
     * The tenant inserted rows are stamped with and updated rows must keep,
     * or null when writes run unconstrained.
     */
    private function writeTenant(): int|string|null
    {
        return $this->tenantModel === null ? null : $this->constraintTenant();
    }

    /**
     * Stamp every row, and refuse rows with different columns: Laravel takes
     * the column list from the first row and binds every row by position,
     * so a shorter row could shift a value into the tenant column.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function stampRows(array $values): array
    {
        $tenant = $this->writeTenant();

        if ($tenant === null || $values === []) {
            return $values;
        }

        $rows = \is_array($values[array_key_first($values)]) ? $values : [$values];
        $columns = null;

        foreach ($rows as $index => $row) {
            if (! \is_array($row)) {
                throw UnsupportedTenantQuery::mixedInsertColumns($this->modelClass());
            }

            $row = $this->stampRow($row, $tenant);
            ksort($row);

            $keys = array_keys($row);

            if ($columns !== null && $keys !== $columns) {
                throw UnsupportedTenantQuery::mixedInsertColumns($this->modelClass());
            }

            $columns = $keys;
            $rows[$index] = $row;
        }

        return $rows;
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $row
     * @return array<TKey|string, mixed>
     */
    private function stampRow(array $row, int|string $tenant): array
    {
        $stamped = false;

        foreach ($row as $column => $value) {
            if (! $this->isTenantColumn($column)) {
                continue;
            }

            $stamped = true;

            if ($value === null) {
                $row[$column] = $tenant;

                continue;
            }

            if (! \is_scalar($value) || (string) $value !== (string) $tenant) {
                throw CrossTenantWriteDenied::forModel(
                    $this->modelClass(),
                    \is_scalar($value) ? (string) $value : get_debug_type($value),
                    (string) $tenant,
                );
            }
        }

        if (! $stamped) {
            $row[Str::afterLast((string) $this->tenantColumn, '.')] = $tenant;
        }

        return $row;
    }

    /**
     * Rows keep the tenant they were written for. Moving them is allowed
     * only inside Tenancy::crossTenant(), as for model saves.
     *
     * @param  array<array-key, mixed>  $values
     */
    private function guardTenantColumn(array $values): void
    {
        $tenant = $this->writeTenant();

        if ($tenant === null || resolve(TenancyManager::class)->crossTenantEnabled()) {
            return;
        }

        foreach ($values as $column => $value) {
            if ($this->isTenantColumn($column)
                && (! \is_scalar($value) || (string) $value !== (string) $tenant)
            ) {
                throw TenantOwnershipImmutable::forModel($this->modelClass());
            }
        }
    }

    /**
     * Build an upsert update clause that changes only the tenant's rows.
     *
     * @param  array<array-key, mixed>  $update
     * @return array{array<string, TenantOnlyValue>, list<mixed>}
     */
    private function tenantOnlyUpdate(array $update, int|string $tenant): array
    {
        $this->guardTenantColumn(array_filter($update, \is_string(...), ARRAY_FILTER_USE_KEY));

        $grammar = $this->grammar;
        $tenantColumn = (string) $this->tenantColumn;
        $table = Str::beforeLast($tenantColumn, '.');

        $columns = [];
        $bindings = [];

        foreach ($update as $key => $value) {
            $bindings[] = $tenant;

            if (\is_int($key)) {
                $column = \is_string($value) ? $value : throw new InvalidArgumentException('Upsert update columns must be strings.');
                $incoming = $this->incomingUpsertValue($column);
            } else {
                $column = $key;
                $incoming = $grammar->parameter($value);

                if (! $grammar->isExpression($value)) {
                    $bindings[] = $value;
                }
            }

            $current = str_contains($column, '.') ? $column : $table.'.'.$column;

            $columns[$column] = new TenantOnlyValue($tenantColumn, $incoming, $current);
        }

        return [$columns, $bindings];
    }

    /**
     * How each grammar refers to the value an upsert tried to insert.
     */
    private function incomingUpsertValue(string $column): string
    {
        $grammar = $this->grammar;

        return match (true) {
            $grammar instanceof SQLiteGrammar, $grammar instanceof PostgresGrammar => $grammar->wrap('excluded.'.$column),
            $grammar instanceof MySqlGrammar => $this->connection instanceof Connection && $this->connection->getConfig('use_upsert_alias')
                ? $grammar->wrap('laravel_upsert_alias.'.$column)
                : 'values('.$grammar->wrap($column).')',
            $grammar instanceof SqlServerGrammar => $grammar->wrap('laravel_source.'.$column),
            default => throw UnsupportedTenantQuery::upsertGrammar($this->modelClass(), $grammar::class),
        };
    }

    private function refuseSubqueryInsert(): void
    {
        if ($this->writeTenant() !== null) {
            throw UnsupportedTenantQuery::subqueryInsert($this->modelClass());
        }
    }

    private function isTenantColumn(int|string $column): bool
    {
        if (! \is_string($column) || $this->tenantColumn === null) {
            return false;
        }

        return strcasecmp($column, $this->tenantColumn) === 0
            || strcasecmp($column, Str::afterLast($this->tenantColumn, '.')) === 0;
    }

    /**
     * @return class-string
     */
    private function modelClass(): string
    {
        return $this->tenantModel ?? self::class;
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
