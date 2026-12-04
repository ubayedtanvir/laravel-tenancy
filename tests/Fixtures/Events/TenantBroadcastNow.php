<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Events;

use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

final class TenantBroadcastNow extends TenantBroadcast implements ShouldBroadcastNow {}
