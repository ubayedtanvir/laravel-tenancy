<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Events;

use Illuminate\Database\Eloquent\Model;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;

/**
 * Tenant isolation was lifted: by Tenancy::crossTenant() when $model is
 * null, otherwise by the model's acrossTenants() or forTenant() scope.
 */
final readonly class CrossTenantAccessGranted
{
    /**
     * @param  ?IsTenant  $tenant  The current tenant, if any.
     * @param  class-string<Model>|null  $model  The model whose scope lifted isolation.
     * @param  int|string|null  $target  The tenant forTenant() was given.
     */
    public function __construct(
        public ?IsTenant $tenant,
        public ?string $model = null,
        public int|string|null $target = null,
    ) {}
}
