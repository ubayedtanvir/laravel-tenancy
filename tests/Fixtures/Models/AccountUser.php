<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use UbayedTanvir\LaravelTenancy\Concerns\HasTenants;
use UbayedTanvir\LaravelTenancy\Concerns\TracksCurrentTenant;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;
use UbayedTanvir\LaravelTenancy\Contracts\TenantMembership;

/**
 * A user that is a tenant of its own (a personal account), and a member
 * of teams, which are the configured tenant model.
 */
final class AccountUser extends Authenticatable implements IsTenant, TenantMembership
{
    use HasTenants;
    use TracksCurrentTenant;

    protected $table = 'users';

    protected $guarded = [];

    /**
     * @return BelongsToMany<Tenant, $this>
     */
    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'tenant_user', 'user_id');
    }
}
