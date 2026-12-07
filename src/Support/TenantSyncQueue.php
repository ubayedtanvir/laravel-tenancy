<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Support;

use Illuminate\Queue\SyncQueue;
use UbayedTanvir\LaravelTenancy\Contracts\NotTenantAware;
use UbayedTanvir\LaravelTenancy\TenancyManager;

/**
 * The sync queue, with jobs run in the tenant that dispatched them and
 * the caller's context given back afterwards.
 *
 * Each job runs isolated from the caller's crossTenant(). Once it has
 * finished, failed() included, the caller's tenant and crossTenant() are
 * restored, whatever the job bound or ended.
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
            fn (): int => resolve(TenancyManager::class)->runWithin($tenant, fn (): int => $this->executeJob($job, $data, $queue)),
        );

        return null;
    }

    /**
     * @param  string  $job
     * @param  mixed  $data
     * @param  string|null  $queue
     * @return int
     */
    protected function executeJob($job, $data = '', $queue = null) // @pest-ignore-type
    {
        $tenancyManager = resolve(TenancyManager::class);

        return $tenancyManager->runWithin(
            $tenancyManager->current(),
            fn (): int => parent::executeJob($job, $data, $queue),
        );
    }
}
