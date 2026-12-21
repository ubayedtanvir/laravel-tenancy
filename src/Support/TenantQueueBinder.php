<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Support;

use Closure;
use Illuminate\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Queue\Events\JobAttempted;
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
 * A worker job's tenant is ended once the job has been attempted, after
 * failed() has run. A job run in-process (sync, deferred, background) is
 * wrapped by TenantSyncQueue, which gives the caller its context back.
 *
 * @internal
 */
final class TenantQueueBinder
{
    public const string KEY = 'tenant_id';

    public const string INCARNATION = 'tenant_incarnation';

    private bool $dispatchingAfterResponsesHeld = false;

    private int|string|null $stamp = null;

    /**
     * @return array<string, int|string>
     */
    public function payload(): array
    {
        $tenancyManager = resolve(TenancyManager::class);

        if (! $tenancyManager->queueTenantAware()) {
            return [];
        }

        $id = $this->stamp ?? $tenancyManager->id();

        if ($id === null) {
            return [];
        }

        $incarnation = resolve(TenantIncarnations::class)->of($id);

        return $incarnation === null
            ? [self::KEY => $id]
            : [self::KEY => $id, self::INCARNATION => $incarnation];
    }

    /**
     * Stamp the payloads of jobs pushed by the callback with the given
     * tenant, which may not be bound in this process.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function stampingAs(int|string $id, Closure $callback): mixed
    {
        $previous = $this->stamp;
        $this->stamp = $id;

        try {
            return $callback();
        } finally {
            $this->stamp = $previous;
        }
    }

    public function restore(JobProcessing $jobProcessing): void
    {
        $tenancyManager = resolve(TenancyManager::class);

        if (! $tenancyManager->queueTenantAware()) {
            return;
        }

        if ($this->jobOptedOut($jobProcessing)) {
            // In-process, the caller's tenant is still bound. TenantSyncQueue
            // restores it once the job has finished.
            $tenancyManager->end();

            return;
        }

        $payload = $jobProcessing->job->payload();
        $id = $payload[self::KEY] ?? null;

        if (! \is_int($id) && ! \is_string($id)) {
            return;   // legitimately tenant-less
        }

        $tenant = resolve(TenantRepository::class)->findByKey($id);

        // A tenant created later under the same key is a different tenant.
        if ($tenant === null || ($payload[self::INCARNATION] ?? null) !== resolve(TenantIncarnations::class)->of($id)) {
            // failed() must not run in whatever tenant happens to be bound.
            $tenancyManager->end();

            // An in-process queue runs handle() even after fail(); throwing
            // makes it fail the job and hand the exception to the caller.
            throw_if($jobProcessing->job instanceof SyncJob, TenantNoLongerExists::class, $id);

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

    public function finish(JobAttempted $jobAttempted): void
    {
        // TenantSyncQueue restores the caller's context instead.
        if ($jobAttempted->job instanceof SyncJob) {
            return;
        }

        $this->reset();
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
