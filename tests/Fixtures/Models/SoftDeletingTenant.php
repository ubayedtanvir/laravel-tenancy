<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;

/**
 * A tenant that is trashed before it is deleted. Needs a `deleted_at`
 * column on the tenants table.
 */
final class SoftDeletingTenant extends Model implements IsTenant
{
    use SoftDeletes;

    protected $table = 'tenants';

    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
