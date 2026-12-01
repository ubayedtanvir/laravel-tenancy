<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use UbayedTanvir\LaravelTenancy\Concerns\HasTenantRelations;
use UbayedTanvir\LaravelTenancy\Concerns\HasTenants;
use UbayedTanvir\LaravelTenancy\Concerns\TracksCurrentTenant;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;
use UbayedTanvir\LaravelTenancy\Contracts\TenantMembership;
use UbayedTanvir\LaravelTenancy\Database\TenantPivot;

final class User extends Authenticatable implements TenantMembership
{
    use HasTenantRelations;
    use HasTenants;
    use TracksCurrentTenant;

    /**
     * The attributes that aren't mass assignable.
     *
     * @var array<string>
     */
    protected $guarded = [];

    /**
     * @return BelongsToMany<Role, $this, RoleUser>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToManyInTenant(Role::class)->using(RoleUser::class)->withPivot('level');
    }

    /**
     * A tenant pivot table without a pivot model: the package supplies one.
     *
     * @return BelongsToMany<Role, $this, TenantPivot>
     */
    public function plainRoles(): BelongsToMany
    {
        return $this->belongsToManyInTenant(Role::class, 'member_roles')->withPivot('level');
    }

    /**
     * @return MorphToMany<Tag, $this, Taggable>
     */
    public function tags(): MorphToMany
    {
        return $this->morphToManyInTenant(Tag::class, 'taggable')->using(Taggable::class)->withPivot('level');
    }

    /**
     * Same pivot, with timestamps and a custom accessor.
     *
     * @return BelongsToMany<Role, $this, RoleUser, 'membership'>
     */
    public function memberships(): BelongsToMany
    {
        return $this->belongsToManyInTenant(Role::class, 'role_user')
            ->using(RoleUser::class)
            ->as('membership')
            ->withPivot('level')
            ->withTimestamps();
    }

    protected function defaultLandingTenant(): ?IsTenant
    {
        return $this->tenants()->first();
    }
}
