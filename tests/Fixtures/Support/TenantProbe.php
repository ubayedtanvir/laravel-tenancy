<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Support;

use UbayedTanvir\LaravelTenancy\Facades\Tenancy;

/**
 * Records the tenant context a piece of deferred work ran in.
 */
final class TenantProbe
{
    /**
     * @var array<string, array{tenant: int|string|null, cross: bool}>
     */
    public static array $seen = [];

    public static function record(string $label): void
    {
        self::$seen[$label] = [
            'tenant' => Tenancy::id(),
            'cross' => Tenancy::crossTenantEnabled(),
        ];
    }

    public static function tenant(string $label): int|string|null
    {
        return self::$seen[$label]['tenant'] ?? null;
    }

    public static function reset(): void
    {
        self::$seen = [];
    }
}
