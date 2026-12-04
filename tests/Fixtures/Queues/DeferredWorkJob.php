<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;

/**
 * Leaves work for later from inside a worker job. The worker runs in another
 * process in real life, so results go through the cache.
 */
final class DeferredWorkJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        defer(fn (): bool => Cache::put('deferred_tenant', Tenancy::id()));

        dispatch(fn (): bool => Cache::put('after_response_tenant', Tenancy::id()))->afterResponse();
    }
}
