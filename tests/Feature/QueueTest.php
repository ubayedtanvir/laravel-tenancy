<?php

declare(strict_types=1);

use Illuminate\Broadcasting\PendingBroadcast;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\TenancyManager;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Events\TenantBroadcast;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Events\TenantBroadcastNow;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Post;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues\CountPostsJob;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues\PlatformJob;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Support\RecordingBroadcaster;

beforeEach(function (): void {
    config([
        'queue.default' => 'database',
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
});

it('does not leak the tenant across a real worker cycle', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'a']);
    $b = Tenant::query()->create(['slug' => 'b']);

    Tenancy::runFor($b, fn () => Post::query()->create(['title' => 'b1']));
    Tenancy::runFor($tenant, fn () => Bus::dispatch(new CountPostsJob));
    Tenancy::end();

    Artisan::call('queue:work', ['--once' => true, '--stop-when-empty' => true]);

    // The job was dispatched under A, which has no posts.
    expect(Cache::get('post_count'))->toBe(0)
        ->and(resolve(TenancyManager::class)->initialized())->toBeFalse();
});

it('does not bind a tenant for a NotTenantAware job', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'a']);

    Tenancy::runFor($tenant, fn () => Bus::dispatch(new PlatformJob));
    Tenancy::end();

    Artisan::call('queue:work', ['--once' => true, '--stop-when-empty' => true]);

    expect(Cache::get('platform_bound'))->toBeFalse();
});

it('fails a job whose tenant was deleted between dispatch and execution', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'a']);

    Tenancy::runFor($tenant, fn () => Bus::dispatch(new CountPostsJob));
    Tenancy::end();

    $tenant->delete();

    Artisan::call('queue:work', ['--once' => true, '--stop-when-empty' => true, '--tries' => 1]);

    expect(DB::table('failed_jobs')->count())->toBe(1);
});

it('does not stamp the payload when tenant-aware queueing is disabled', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'a']);
    Tenancy::initialize($tenant);
    Tenancy::shouldQueueBeTenantAware(value: false);

    Bus::dispatch(new CountPostsJob);

    $raw = DB::table('jobs')->value('payload');
    $payload = is_string($raw) ? json_decode($raw, associative: true) : [];

    expect($payload)->not->toHaveKey('tenant_id');
});

/**
 * @return list<int|string|null>
 */
function stampedTenants(): array
{
    return DB::table('jobs')->orderBy('id')->pluck('payload')
        ->map(function (mixed $payload): int|string|null {
            $decoded = \is_string($payload) ? json_decode($payload, associative: true) : null;
            $tenant = \is_array($decoded) ? ($decoded['tenant_id'] ?? null) : null;

            return \is_int($tenant) || \is_string($tenant) ? $tenant : null;
        })
        ->values()
        ->all();
}

describe('jobs returned from runFor()', function (): void {
    it('stamps a job returned from runFor() with that tenant', function (Closure $dispatch): void {
        $a = Tenant::query()->create(['slug' => 'a']);
        $b = Tenant::query()->create(['slug' => 'b']);

        Tenancy::initialize($b);

        Tenancy::runFor($a, $dispatch);

        expect(stampedTenants())->toBe([$a->getKey()])
            ->and(Tenancy::id())->toBe($b->getKey());
    })->with([
        'dispatch()' => fn (): PendingDispatch => dispatch(new CountPostsJob),
        'Job::dispatch()' => fn (): PendingDispatch => dispatch(new CountPostsJob),
        'a queued closure' => fn (): PendingDispatch => dispatch(function (): void {}),
        'a chain, dispatched at once' => fn () => Bus::chain([new CountPostsJob, new CountPostsJob])->dispatch(),
        'a configured dispatch' => fn () => dispatch(new CountPostsJob)->onQueue('default')->delay(0),
    ]);

    it('stamps a job returned from runFor() when no tenant was bound before', function (): void {
        $a = Tenant::query()->create(['slug' => 'a']);

        Tenancy::runFor($a, fn (): PendingDispatch => dispatch(new CountPostsJob));

        expect(stampedTenants())->toBe([$a->getKey()])
            ->and(Tenancy::initialized())->toBeFalse();
    });

    it('stamps jobs returned in an array or Collection with that tenant', function (Closure $dispatch, mixed $expected): void {
        $a = Tenant::query()->create(['slug' => 'a']);
        $b = Tenant::query()->create(['slug' => 'b']);

        Tenancy::initialize($b);

        expect(Tenancy::runFor($a, $dispatch))->toEqual($expected)
            ->and(stampedTenants())->toBe([$a->getKey(), $a->getKey()])
            ->and(Tenancy::id())->toBe($b->getKey());
    })->with([
        'an array' => [fn (): array => [dispatch(new CountPostsJob), dispatch(new CountPostsJob)], [null, null]],
        'a keyed array, with other values' => [fn (): array => ['one' => dispatch(new CountPostsJob), 'two' => dispatch(new CountPostsJob), 'kept' => 'x'], ['one' => null, 'two' => null, 'kept' => 'x']],
        'a Collection' => [fn (): Collection => collect([1, 2])->map(fn (): PendingDispatch => dispatch(new CountPostsJob)), collect([null, null])],
    ]);

    it('stamps jobs returned from each() with each tenant', function (): void {
        $a = Tenant::query()->create(['slug' => 'a']);
        $b = Tenant::query()->create(['slug' => 'b']);

        Tenancy::each(fn (): PendingDispatch => dispatch(new CountPostsJob));

        expect(stampedTenants())->toBe([$a->getKey(), $b->getKey()]);
    });

    it('broadcasts a returned PendingBroadcast in that tenant', function (Closure $broadcast, array $stamped, array $broadcastAs): void {
        config([
            'broadcasting.default' => 'recording',
            'broadcasting.connections.recording' => ['driver' => 'recording'],
        ]);
        Broadcast::extend('recording', fn (): RecordingBroadcaster => new RecordingBroadcaster);
        RecordingBroadcaster::$tenants = [];

        $a = Tenant::query()->create(['slug' => 'a']);
        $b = Tenant::query()->create(['slug' => 'b']);

        $keys = ['a' => $a->getKey(), 'b' => $b->getKey()];

        Tenancy::initialize($b);

        expect(Tenancy::runFor($a, $broadcast))->toBeNull()
            ->and(stampedTenants())->toBe(array_map(fn (string $slug): int|string => $keys[$slug], $stamped))
            ->and(RecordingBroadcaster::$tenants)->toBe(array_map(fn (string $slug): int|string => $keys[$slug], $broadcastAs));
    })->with([
        'queued' => [fn (): PendingBroadcast => broadcast(new TenantBroadcast), ['a'], []],
        'now' => [fn (): PendingBroadcast => broadcast(new TenantBroadcastNow), [], ['a']],
    ]);

    it('returns null for a returned PendingDispatch and other values unchanged', function (): void {
        $a = Tenant::query()->create(['slug' => 'a']);

        expect(Tenancy::runFor($a, fn (): PendingDispatch => dispatch(new CountPostsJob)))->toBeNull()
            ->and(Tenancy::runFor($a, fn (): string => 'value'))->toBe('value');
    });

    it('still restores the previous tenant when the dispatch fails', function (): void {
        $a = Tenant::query()->create(['slug' => 'a']);
        $b = Tenant::query()->create(['slug' => 'b']);

        Tenancy::initialize($b);

        expect(fn () => Tenancy::runFor($a, fn (): PendingDispatch => dispatch(new CountPostsJob)->onConnection('missing')))
            ->toThrow(InvalidArgumentException::class)
            ->and(Tenancy::id())->toBe($b->getKey())
            ->and(stampedTenants())->toBe([]);
    });
});
