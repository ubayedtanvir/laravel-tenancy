<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Database;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

/**
 * An upsert update value that applies only to the tenant's own row:
 * `CASE WHEN tenant = ? THEN new value ELSE current value END`.
 *
 * @internal
 */
final readonly class TenantOnlyValue implements Expression
{
    public function __construct(
        private string $tenantColumn,
        private string $incoming,
        private string $current,
    ) {}

    public function getValue(Grammar $grammar): string
    {
        return \sprintf(
            'case when %s = ? then %s else %s end',
            $grammar->wrap($this->tenantColumn),
            $this->incoming,
            $grammar->wrap($this->current),
        );
    }
}
