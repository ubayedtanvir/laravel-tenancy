<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Support;

use Illuminate\Contracts\Broadcasting\Broadcaster;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;

/**
 * Records the tenant bound when each event is broadcast.
 */
final class RecordingBroadcaster implements Broadcaster
{
    /**
     * @var list<int|string|null>
     */
    public static array $tenants = [];

    public function auth($request): mixed // @pest-ignore-type
    {
        return null;
    }

    public function validAuthenticationResponse($request, $result): mixed // @pest-ignore-type
    {
        return null;
    }

    /**
     * @param  array<int, mixed>  $channels
     * @param  string  $event
     * @param  array<string, mixed>  $payload
     */
    public function broadcast(array $channels, $event, array $payload = []): void // @pest-ignore-type
    {
        self::$tenants[] = Tenancy::id();
    }
}
