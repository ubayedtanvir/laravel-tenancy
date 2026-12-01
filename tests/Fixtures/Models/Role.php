<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use UbayedTanvir\LaravelTenancy\Concerns\HasTenantRelations;

/**
 * A global (not tenant-scoped) model linked to users per tenant.
 */
final class Role extends Model
{
    use HasTenantRelations;

    public $timestamps = false;

    protected $guarded = [];

    /**
     * The inverse side, declared on the other model.
     *
     * @return BelongsToMany<User, $this, RoleUser>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToManyInTenant(User::class)->using(RoleUser::class)->withPivot('level');
    }
}
