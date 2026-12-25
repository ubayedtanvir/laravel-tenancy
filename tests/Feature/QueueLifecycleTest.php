<?php

declare(strict_types=1);

use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use UbayedTanvir\LaravelTenancy\Exceptions\TenantNoLongerExists;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Support\TenantBackgroundQueue;
use UbayedTanvir\LaravelTenancy\Support\TenantQueueBinder;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Concurrency\DeferringProcessDriver;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Post;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues\DispatchesSyncJobJob;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues\LifecycleJob;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues\PlatformJob;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues\UniquePerTenantJob;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Support\TenantProbe;

/*
 * A job runs in the tenant that dispatched it, from before handle() until
 * after failed(), and then gives back exactly the context it found: the
 * caller's for a job run in-process, none for a worker.
 */

beforeEach(function (): void {
    config([
        'queue.default' => 'sync',
        'queue.connections.sync' => ['driver' => 'sync'],
        'queue.connections.deferred' => ['driver' => 'deferred'],
        'queue.connections.background' => ['driver' => 'background'],
        'queue.connections.database' => [
            'driver' => 'database',
            'connection' => config('database.default'),
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
            'after_commit' => false,
        ],
        'queue.failed' => [
            'driver' => 'database-uuids',
            'database' => config('database.default'),
            'table' => 'failed_jobs',
        ],
    ]);

    TenantProbe::reset();
    DeferringProcessDriver::$serialized = [];

    $this->a = Tenant::query()->create(['slug' => 'a']);
    $this->b = Tenant::query()->create(['slug' => 'b']);

    Tenancy::runFor($this->a, fn () => Post::query()->create(['title' => 'a1']));
    Tenancy::runFor($this->b, fn () => Post::query()->create(['title' => 'b1']));
});

/**
 * @return array<string, string>
 */
function postTitles(): array
{
    /** @var array<string, string> */
    return DB::table('posts')->orderBy('id')->pluck('title', 'tenant_id')->all();
}

describe('sync jobs', function (): void {
    it("keeps the caller's tenant after the job", function (): void {
        Tenancy::initialize($this->a);

        dispatch(new LifecycleJob);

        expect(TenantProbe::tenant('handle'))->toBe($this->a->getKey())
            ->and(Tenancy::id())->toBe($this->a->getKey());
    });

    it("keeps the caller's tenant after a job that ends or switches it", function (): void {
        Tenancy::initialize($this->a);

        dispatch(fn () => Tenancy::end());
        dispatch(fn () => Tenancy::initialize(Tenant::query()->where('slug', 'b')->firstOrFail()));

        expect(Tenancy::id())->toBe($this->a->getKey());
    });

    it('keeps no tenant bound after a job dispatched with none', function (): void {
        dispatch(new LifecycleJob);

        expect(TenantProbe::tenant('handle'))->toBeNull()
            ->and(Tenancy::initialized())->toBeFalse();
    });

    it("runs the job isolated from crossTenant() and keeps the caller's crossTenant() afterwards", function (): void {
        Tenancy::initialize($this->a);

        Tenancy::crossTenant(function (): void {
            dispatch(new LifecycleJob);

            TenantProbe::record('caller');
        });

        expect(TenantProbe::$seen['handle'])->toBe(['tenant' => $this->a->getKey(), 'cross' => false])
            ->and(TenantProbe::$seen['caller'])->toBe(['tenant' => $this->a->getKey(), 'cross' => true]);
    });

    it("runs a NotTenantAware job with no tenant and keeps the caller's afterwards", function (Closure $dispatch): void {
        Tenancy::initialize($this->a);

        $dispatch();

        expect(Cache::get('platform_bound'))->toBeFalse()
            ->and(Tenancy::id())->toBe($this->a->getKey());
    })->with([
        'dispatch()' => function (): void {
            dispatch(new PlatformJob);
        },
        'dispatchSync()' => function (): void {
            dispatch_sync(new PlatformJob);
        },
        'afterCommit()' => function (): void {
            DB::transaction(function (): void {
                dispatch(new PlatformJob)->afterCommit();
            });
        },
        'deferred' => function (): void {
            dispatch(new PlatformJob)->onConnection('deferred');

            resolve(DeferredCallbackCollection::class)->invoke();
        },
    ]);

    it("keeps the caller's tenant when tenant-aware queueing is disabled", function (): void {
        Tenancy::initialize($this->a);
        Tenancy::shouldQueueBeTenantAware(value: false);

        dispatch(new LifecycleJob);

        expect(Tenancy::id())->toBe($this->a->getKey());
    });

    it("runs failed() in the job's tenant, isolated from the caller's crossTenant()", function (): void {
        Tenancy::initialize($this->a);

        $thrown = rescue(fn () => Tenancy::crossTenant(function (): void {
            dispatch(new LifecycleJob(throws: true));
        }), fn (Throwable $throwable): Throwable => $throwable, report: false);

        expect($thrown)->toBeInstanceOf(RuntimeException::class)
            ->and(TenantProbe::$seen['failed'])->toBe(['tenant' => $this->a->getKey(), 'cross' => false])
            ->and(postTitles())->toBe([$this->a->getKey() => 'failed', $this->b->getKey() => 'b1'])
            ->and(Tenancy::id())->toBe($this->a->getKey())
            ->and(Tenancy::crossTenantEnabled())->toBeFalse();
    });

    it('refuses a job whose tenant no longer exists without running handle()', function (): void {
        Tenancy::initialize($this->a);
        $this->a->delete();

        expect(fn (): PendingDispatch => dispatch(new LifecycleJob))->toThrow(TenantNoLongerExists::class);

        expect(TenantProbe::$seen)->not->toHaveKey('handle')
            ->and(TenantProbe::$seen['failed'])->toBe(['tenant' => null, 'cross' => false])
            ->and(postTitles()[$this->b->getKey()])->toBe('b1');
    });
});

describe('deferred jobs', function (): void {
    it('runs the job in the dispatching tenant and leaves the context as it was', function (): void {
        Tenancy::initialize($this->a);

        dispatch(new LifecycleJob)->onConnection('deferred');

        Tenancy::runFor($this->b, fn () => resolve(DeferredCallbackCollection::class)->invoke());

        expect(TenantProbe::tenant('handle'))->toBe($this->a->getKey())
            ->and(Tenancy::id())->toBe($this->a->getKey());
    });

    it('refuses a job whose tenant no longer exists without running handle()', function (): void {
        Tenancy::initialize($this->a);

        dispatch(new LifecycleJob)->onConnection('deferred');

        $this->a->delete();

        Exceptions::fake();

        resolve(DeferredCallbackCollection::class)->invoke();

        Exceptions::assertReported(TenantNoLongerExists::class);

        expect(TenantProbe::$seen)->not->toHaveKey('handle');
    });
});

describe('background jobs', function (): void {
    beforeEach(function (): void {
        Concurrency::extend('process', fn (): DeferringProcessDriver => new DeferringProcessDriver);
    });

    it('runs the job in the dispatching tenant in the child process', function (): void {
        Tenancy::initialize($this->a);

        dispatch(new LifecycleJob)->onConnection('background');

        // The child process starts with no tenant.
        Tenancy::end();
        DeferringProcessDriver::runChildren();

        expect(TenantProbe::tenant('handle'))->toBe($this->a->getKey())
            ->and(Tenancy::initialized())->toBeFalse();
    });

    it('runs a job dispatched with no tenant with none', function (): void {
        dispatch(new LifecycleJob)->onConnection('background');

        Tenancy::initialize($this->b);
        Tenancy::end();
        DeferringProcessDriver::runChildren();

        expect(TenantProbe::$seen['handle'])->toBe(['tenant' => null, 'cross' => false]);
    });

    it('runs failed() in the dispatching tenant in the child process', function (): void {
        Tenancy::initialize($this->a);

        dispatch(new LifecycleJob(throws: true))->onConnection('background');

        Tenancy::end();

        expect(DeferringProcessDriver::runChildren(...))->toThrow(RuntimeException::class)
            ->and(TenantProbe::tenant('failed'))->toBe($this->a->getKey())
            ->and(postTitles())->toBe([$this->a->getKey() => 'failed', $this->b->getKey() => 'b1']);
    });

    it('refuses a job whose tenant no longer exists without running handle()', function (): void {
        Tenancy::initialize($this->a);

        dispatch(new LifecycleJob)->onConnection('background');

        Tenancy::end();
        $this->a->delete();

        expect(DeferringProcessDriver::runChildren(...))->toThrow(TenantNoLongerExists::class)
            ->and(TenantProbe::$seen)->not->toHaveKey('handle')
            ->and(resolve(TenantQueueBinder::class)->payload())->toBe([]);
    });

    it('runs the job with no tenant when tenant-aware queueing is disabled', function (): void {
        Tenancy::initialize($this->a);
        Tenancy::shouldQueueBeTenantAware(value: false);

        dispatch(new LifecycleJob)->onConnection('background');

        Tenancy::end();
        DeferringProcessDriver::runChildren();

        expect(TenantProbe::tenant('handle'))->toBeNull();
    });

    it('replaces the background driver', function (): void {
        expect(Queue::connection('background'))->toBeInstanceOf(TenantBackgroundQueue::class);
    });
});

describe('worker jobs', function (): void {
    it("runs failed() in the job's tenant and ends it afterwards", function (): void {
        Tenancy::runFor($this->a, fn () => dispatch(new LifecycleJob(throws: true))->onConnection('database'));

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true, '--tries' => 1]);

        expect(TenantProbe::$seen['failed'])->toBe(['tenant' => $this->a->getKey(), 'cross' => false])
            ->and(postTitles())->toBe([$this->a->getKey() => 'failed', $this->b->getKey() => 'b1'])
            ->and(Tenancy::initialized())->toBeFalse();
    });

    it('ends the tenant after a job that is released for a retry', function (): void {
        Tenancy::runFor($this->a, fn () => dispatch(new LifecycleJob(throws: true))->onConnection('database'));

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true, '--tries' => 3]);

        expect(TenantProbe::tenant('handle'))->toBe($this->a->getKey())
            ->and(TenantProbe::$seen)->not->toHaveKey('failed')
            ->and(Tenancy::initialized())->toBeFalse();
    });

    it("keeps the job's context after it runs a sync job", function (): void {
        Tenancy::runFor($this->a, fn () => dispatch(new DispatchesSyncJobJob)->onConnection('database'));

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);

        expect(TenantProbe::tenant('handle'))->toBe($this->a->getKey())
            ->and(TenantProbe::tenant('after_sync_job'))->toBe($this->a->getKey())
            ->and(TenantProbe::tenant('after_response'))->toBe($this->a->getKey())
            ->and(Tenancy::initialized())->toBeFalse();
    });

    it("refuses a deleted tenant's job once another tenant has its key", function (): void {
        Tenancy::runFor($this->a, fn () => dispatch(new LifecycleJob)->onConnection('database'));

        $id = $this->a->getKey();
        $this->a->delete();
        $successor = Tenant::query()->create(['id' => $id, 'slug' => 'successor']);

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true, '--tries' => 1]);

        expect(TenantProbe::$seen)->not->toHaveKey('handle')
            ->and(TenantProbe::$seen['failed'])->toBe(['tenant' => null, 'cross' => false])
            ->and(DB::table('failed_jobs')->value('exception'))->toContain(TenantNoLongerExists::class);

        // The new tenant's own jobs run.
        TenantProbe::reset();
        Tenancy::runFor($successor, fn () => dispatch(new LifecycleJob)->onConnection('database'));

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);

        expect(TenantProbe::tenant('handle'))->toBe($id);
    });

    it("runs a tenant's waiting job after its delete is rolled back", function (Closure $delete): void {
        Tenancy::runFor($this->a, fn () => dispatch(new LifecycleJob)->onConnection('database'));

        $delete($this->a);

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true, '--tries' => 1]);

        expect(TenantProbe::tenant('handle'))->toBe($this->a->getKey())
            ->and(DB::table('failed_jobs')->count())->toBe(0);
    })->with([
        'transaction' => function (Tenant $tenant): void {
            rescue(fn () => DB::transaction(function () use ($tenant): void {
                $tenant->delete();

                throw new RuntimeException('roll back');
            }), report: false);
        },
        'savepoint' => function (Tenant $tenant): void {
            DB::transaction(function () use ($tenant): void {
                rescue(fn () => DB::transaction(function () use ($tenant): void {
                    $tenant->delete();

                    throw new RuntimeException('roll back');
                }), report: false);
            });
        },
    ]);

    it("refuses a deleted tenant's job once the delete is committed and its key reused", function (): void {
        Tenancy::runFor($this->a, fn () => dispatch(new LifecycleJob)->onConnection('database'));

        $id = $this->a->getKey();
        DB::transaction(fn () => $this->a->delete());
        Tenant::query()->create(['id' => $id, 'slug' => 'successor']);

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true, '--tries' => 1]);

        expect(TenantProbe::$seen)->not->toHaveKey('handle')
            ->and(DB::table('failed_jobs')->value('exception'))->toContain(TenantNoLongerExists::class);
    });

    it('leaves the payload as it was for a tenant whose key was never reused', function (): void {
        Tenancy::runFor($this->a, fn () => dispatch(new LifecycleJob)->onConnection('database'));

        $payload = json_decode((string) DB::table('jobs')->value('payload'), associative: true);

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);

        expect($payload)->toHaveKey(TenantQueueBinder::KEY)
            ->and($payload)->not->toHaveKey(TenantQueueBinder::INCARNATION)
            ->and(TenantProbe::tenant('handle'))->toBe($this->a->getKey());
    });

    it('ends the tenant after a successful job', function (): void {
        Tenancy::runFor($this->a, fn () => dispatch(new LifecycleJob)->onConnection('database'));

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);

        expect(TenantProbe::tenant('handle'))->toBe($this->a->getKey())
            ->and(Tenancy::initialized())->toBeFalse();
    });
});

describe('unique jobs', function (): void {
    it('keeps one lock per tenant when uniqueId() includes the tenant', function (): void {
        Tenancy::runFor($this->a, function (): void {
            dispatch(new UniquePerTenantJob)->onConnection('database');
            dispatch(new UniquePerTenantJob)->onConnection('database');
        });

        Tenancy::runFor($this->b, fn () => dispatch(new UniquePerTenantJob)->onConnection('database'));

        expect(DB::table('jobs')->count())->toBe(2);

        Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true]);

        expect(array_keys(TenantProbe::$seen))->toBe(['unique:'.$this->a->getKey(), 'unique:'.$this->b->getKey()])
            ->and(DB::table('failed_jobs')->count())->toBe(0);

        Tenancy::runFor($this->a, fn () => dispatch(new UniquePerTenantJob)->onConnection('database'));

        expect(DB::table('jobs')->count())->toBe(1);
    });
});
