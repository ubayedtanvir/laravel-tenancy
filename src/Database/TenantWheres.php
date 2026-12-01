<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Database;

use Illuminate\Database\Query\Builder;

/**
 * @internal
 */
final class TenantWheres
{
    /**
     * Move every existing where clause into one parenthesised group.
     *
     * SQL binds AND tighter than OR, so a tenant predicate appended to
     * `a OR b` would only constrain `b`. Grouping first makes the predicate
     * apply to the whole condition, whatever the clauses contain: orWhere,
     * raw SQL or expressions. Bindings stay in place because the group is
     * compiled at the same position.
     */
    public static function group(Builder $query): void
    {
        if ($query->wheres === []) {
            return;
        }

        $group = $query->forNestedWhere();
        $group->wheres = array_map(self::endRawClause(...), $query->wheres);

        $query->wheres = [['type' => 'Nested', 'query' => $group, 'boolean' => 'and']];
    }

    /**
     * End raw SQL with a newline so a trailing `--` comment cannot swallow
     * the closing parenthesis and the tenant predicate after it.
     */
    private static function endRawClause(mixed $where): mixed
    {
        if (\is_array($where) && ($where['type'] ?? null) === 'raw' && \is_string($where['sql'] ?? null)) {
            $where['sql'] .= "\n";
        }

        return $where;
    }

    public static function constrain(Builder $query, string $column, int|string $tenant): void
    {
        self::group($query);

        $query->where($column, '=', $tenant);
    }
}
