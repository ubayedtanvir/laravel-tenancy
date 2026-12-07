<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Support\TenantProbe;

final class DispatchesSyncJobJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        dispatch(new LifecycleJob)->onConnection('sync');

        dispatch(fn () => TenantProbe::record('after_response'))->afterResponse();

        TenantProbe::record('after_sync_job');
    }
}
