<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;

/**
 * Composite-keyed tenant pivot: (tenant_id, user_id, role_id).
 */
final class RoleUser extends Pivot
{
    use BelongsToTenant;

    protected $table = 'role_user';
}
