<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

class TenantBroadcast implements ShouldBroadcast
{
    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new Channel('tenant')];
    }
}
