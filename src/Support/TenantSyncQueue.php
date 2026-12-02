<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Support;

use Closure;
use Illuminate\Queue\SyncQueue;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;
use UbayedTanvir\LaravelTenancy\Contracts\NotTenantAware;
use UbayedTanvir\LaravelTenancy\TenancyManager;

/**
 * The sync queue, with after-commit jobs run in the tenant that
 * dispatched them.
 *
 * Laravel runs an after-commit sync job, and builds its payload, only
 * when the transaction commits. By then runFor() may have restored
 * another tenant, so the job would be stamped with, and run in, the
 * tenant bound at commit. The tenant is captured at dispatch instead.
 *
 * @internal
 */
final class TenantSyncQueue extends SyncQueue
{
    /**
     * @param  string  $job
     * @param  mixed  $data
     * @param  string|null  $queue
     * @return mixed
     */
    public function push($job, $data = '', $queue = null) // @pest-ignore-type
    {
        if (! $this->shouldDispatchAfterCommit($job)
            || ! $this->container->bound('db.transactions')
            || ! resolve(TenancyManager::class)->queueTenantAware()
            || is_a($job, NotTenantAware::class, allow_string: true)
        ) {
            return parent::push($job, $data, $queue);
        }

        $this->registerRollbackCallbacksForJobsThatDispatchAfterCommit($job);

        $tenant = resolve(TenancyManager::class)->current();

        // Resolve the 'db.transactions' key, not the manager's class name:
        // the framework binds the live manager only under this key, and the
        // class name builds a new, empty manager that runs the job at once,
        // before commit and even on rollback.
        $this->container->make('db.transactions')->addCallback(
            fn (): int => $this->runAs($tenant, fn (): int => $this->executeJob($job, $data, $queue)),
        );

        return null;
    }

    /**
     * @param  Closure(): int  $callback
     */
    private function runAs(?IsTenant $tenant, Closure $callback): int
    {
        $tenancyManager = resolve(TenancyManager::class);

        if ($tenant instanceof IsTenant) {
            return $tenancyManager->runFor($tenant, $callback);
        }

        $previous = $tenancyManager->current();
        $tenancyManager->end();

        try {
            return $callback();
        } finally {
            if ($previous instanceof IsTenant) {
                $tenancyManager->initialize($previous);
            }
        }
    }
}
