<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use UbayedTanvir\LaravelTenancy\Concerns\TracksCurrentTenant;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;

/**
 * A user left with Laravel's default guard.
 */
final class GuardedUser extends Authenticatable
{
    use TracksCurrentTenant;

    protected $table = 'users';

    protected function defaultLandingTenant(): ?IsTenant
    {
        return Tenant::query()->first();
    }
}
