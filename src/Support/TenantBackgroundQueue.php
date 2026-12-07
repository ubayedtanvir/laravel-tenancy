<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Support;

use Illuminate\Contracts\Concurrency\Driver;
use Illuminate\Queue\BackgroundQueue;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Queue;

/**
 * The background queue, with jobs run in the tenant that dispatched them.
 *
 * Laravel builds the job's payload in the child process, which starts
 * with no tenant. The tenant is captured here and stamped there instead.
 *
 * @internal
 */
final class TenantBackgroundQueue extends BackgroundQueue
{
    /**
     * @param  string  $job
     * @param  mixed  $data
     * @param  string|null  $queue
     * @return mixed
     */
    public function push($job, $data = '', $queue = null) // @pest-ignore-type
    {
        $id = resolve(TenantQueueBinder::class)->payload()[TenantQueueBinder::KEY] ?? null;

        $driver = Concurrency::driver('process');

        if ($id === null || ! $driver instanceof Driver) {
            return parent::push($job, $data, $queue);
        }

        $driver->defer(
            static fn (): mixed => resolve(TenantQueueBinder::class)->stampingAs(
                $id,
                static fn (): mixed => Queue::connection('sync')->push($job, $data, $queue),
            ),
        );

        return null;
    }
}
