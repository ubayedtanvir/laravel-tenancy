<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Support;

use Closure;
use Illuminate\Http\Request;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;

/**
 * Settings registered at boot (Tenancy::resolveUsing(), shouldQueueBeTenantAware()).
 *
 * Bound as a singleton, so they outlive the scoped TenancyManager, which
 * queue workers and Octane flush between jobs and requests.
 *
 * @internal
 */
final class TenancySettings
{
    /** @var (Closure(Request): (IsTenant|null))|null */
    public ?Closure $resolver = null;

    public ?bool $queueTenantAware = null;
}
