<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;

/**
 * Tenant-scoped model with soft deletes.
 */
final class Note extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $guarded = [];
}
