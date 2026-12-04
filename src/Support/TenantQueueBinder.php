<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Support;

use Illuminate\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use UbayedTanvir\LaravelTenancy\Contracts\NotTenantAware;
use UbayedTanvir\LaravelTenancy\Contracts\TenantRepository;
use UbayedTanvir\LaravelTenancy\Exceptions\TenantNoLongerExists;
use UbayedTanvir\LaravelTenancy\TenancyManager;

/**
 * Stamps outgoing payloads with the tenant ID and restores context when
 * a job is processed.
 *
 * @internal
 */
final class TenantQueueBinder
{
    public const string KEY = 'tenant_id';

    private bool $dispatchingAfterResponsesHeld = false;

    /**
     * @return array<string, int|string>
     */
    public function payload(): array
    {
        $tenancyManager = resolve(TenancyManager::class);

        if (! $tenancyManager->queueTenantAware()) {
            return [];
        }

        $id = $tenancyManager->id();

        return $id === null ? [] : [self::KEY => $id];
    }

    public function restore(JobProcessing $jobProcessing): void
    {
        $tenancyManager = resolve(TenancyManager::class);

        if (! $tenancyManager->queueTenantAware() || $this->jobOptedOut($jobProcessing)) {
            return;
        }

        $id = $jobProcessing->job->payload()[self::KEY] ?? null;

        if (! \is_int($id) && ! \is_string($id)) {
            return;   // legitimately tenant-less
        }

        $tenant = resolve(TenantRepository::class)->findByKey($id);

        if ($tenant === null) {
            // Fail the job explicitly; running without a tenant would throw less clearly.
            $jobProcessing->job->fail(new TenantNoLongerExists($id));

            return;
        }

        $tenancyManager->initialize($tenant);

        // A worker never terminates the application between jobs, so an
        // after-response dispatch would wait for the worker to exit and run
        // with no tenant. Run it inline, in the job's tenant, instead.
        if (! $jobProcessing->job instanceof SyncJob) {
            $this->setDispatchingAfterResponses(allowed: false);
        }
    }

    public function reset(): void
    {
        $this->setDispatchingAfterResponses(allowed: true);

        resolve(TenancyManager::class)->end();
    }

    private function setDispatchingAfterResponses(bool $allowed): void
    {
        if ($this->dispatchingAfterResponsesHeld === ! $allowed) {
            return;
        }

        $dispatcher = resolve(Dispatcher::class);

        if (! $dispatcher instanceof BusDispatcher) {
            return;
        }

        $allowed
            ? $dispatcher->withDispatchingAfterResponses()
            : $dispatcher->withoutDispatchingAfterResponses();

        $this->dispatchingAfterResponsesHeld = ! $allowed;
    }

    private function jobOptedOut(JobProcessing $jobProcessing): bool
    {
        $name = $jobProcessing->job->resolveName();

        return $name !== null
            && class_exists($name)
            && is_subclass_of($name, NotTenantAware::class);
    }
}
