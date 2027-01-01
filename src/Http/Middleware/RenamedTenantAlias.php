<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Http\Middleware;

use UbayedTanvir\LaravelTenancy\Exceptions\TenancyException;

/**
 * Refuse the old [tenant] alias, which reads as a full tenant check but
 * only identified the tenant.
 *
 * @internal
 */
final readonly class RenamedTenantAlias
{
    public function handle(): never
    {
        throw new TenancyException(
            'The [tenant] middleware alias was renamed to [tenant.identify]. It never checked '.
            'membership: use [tenant.identify, tenant.required, tenant.member], or define a '.
            '[tenant] middleware group.'
        );
    }
}
