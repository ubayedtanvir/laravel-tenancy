<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;

/**
 * A tenant-scoped model left with Laravel's default guard.
 */
final class GuardedPost extends Model
{
    use BelongsToTenant;

    protected $table = 'posts';
}
