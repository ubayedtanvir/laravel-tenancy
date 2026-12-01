<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Database;

use Illuminate\Contracts\Database\Query\ConditionExpression;
use Illuminate\Database\Grammar;

/**
 * A tenant predicate resolved when the SQL is compiled, not when the
 * query is built.
 *
 * Relation constraints are copied into other queries (eager loads,
 * whereHas, withCount) and relation objects can be held across a tenant
 * change. Resolving at compile time makes all of them follow the tenant
 * that is current when the query runs.
 *
 * @internal
 */
final readonly class TenantConstraint implements ConditionExpression
{
    /**
     * @param  class-string  $subject
     */
    public function __construct(
        private string $column,
        private string $subject,
    ) {}

    public function getValue(Grammar $grammar): string
    {
        $tenant = TenantScope::tenantFor($this->subject);

        if ($tenant === null) {
            return '1 = 1';
        }

        return $grammar->wrap($this->column).' = '.(\is_int($tenant)
            ? (string) $tenant
            : $grammar->escape($tenant));
    }
}
