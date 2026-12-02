<?php

declare(strict_types=1);

use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Support\TenantSyncQueue;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues\RecordTenantAfterCommitJob;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues\RecordTenantJob;

/*
 * After-commit jobs on the sync connection must run once the transaction
 * commits, never on rollback, and in the tenant that dispatched them.
 */

beforeEach(function (): void {
    config([
        'queue.default' => 'sync',
        'queue.connections.sync' => ['driver' => 'sync'],
        'queue.connections.sync-after-commit' => ['driver' => 'sync', 'after_commit' => true],
    ]);

    RecordTenantJob::$runs = [];

    $this->a = Tenant::query()->create(['slug' => 'a']);
    $this->b = Tenant::query()->create(['slug' => 'b']);
});

dataset('after-commit jobs', [
    'afterCommit()' => function (): void {
        dispatch(new RecordTenantJob)->afterCommit();
    },
    'ShouldQueueAfterCommit' => function (): void {
        dispatch(new RecordTenantAfterCommitJob);
    },
    'after_commit connection' => function (): void {
        dispatch(new RecordTenantJob)->onConnection('sync-after-commit');
    },
]);

it('replaces the sync driver', function (): void {
    expect(Queue::connection('sync'))->toBeInstanceOf(TenantSyncQueue::class);
});

it('runs an after-commit job only once the transaction commits', function (Closure $dispatch): void {
    Tenancy::initialize($this->a);

    $level = DB::transactionLevel();

    DB::transaction(function () use ($dispatch): void {
        $dispatch();

        expect(RecordTenantJob::$runs)->toBe([]);
    });

    expect(RecordTenantJob::$runs)->toBe([['tenant' => $this->a->getKey(), 'level' => $level]]);
})->with('after-commit jobs');

it('does not run an after-commit job when the transaction rolls back', function (Closure $dispatch): void {
    Tenancy::initialize($this->a);

    rescue(fn () => DB::transaction(function () use ($dispatch): void {
        $dispatch();

        throw new RuntimeException('roll back');
    }), report: false);

    expect(RecordTenantJob::$runs)->toBe([]);
})->with('after-commit jobs');

it('runs an after-commit job in the tenant that dispatched it', function (Closure $dispatch): void {
    Tenancy::initialize($this->b);

    DB::transaction(fn () => Tenancy::runFor($this->a, $dispatch));

    expect(array_column(RecordTenantJob::$runs, 'tenant'))->toBe([$this->a->getKey()])
        ->and(Tenancy::id())->toBe($this->b->getKey());
})->with('after-commit jobs');

it('runs an after-commit job dispatched with no tenant with no tenant', function (): void {
    DB::transaction(function (): void {
        dispatch(new RecordTenantJob)->afterCommit();

        Tenancy::initialize($this->b);
    });

    expect(array_column(RecordTenantJob::$runs, 'tenant'))->toBe([null])
        ->and(Tenancy::id())->toBe($this->b->getKey());
});

it('runs other sync jobs at once, as before', function (): void {
    Tenancy::initialize($this->a);

    DB::transaction(function (): void {
        dispatch(new RecordTenantJob);

        expect(array_column(RecordTenantJob::$runs, 'tenant'))->toBe([$this->a->getKey()]);
    });
});

it('runs a job returned from runFor() in that tenant', function (): void {
    Tenancy::initialize($this->b);

    Tenancy::runFor($this->a, fn (): PendingDispatch => dispatch(new RecordTenantJob));
    DB::transaction(fn () => Tenancy::runFor($this->a, fn () => dispatch(new RecordTenantJob)->afterCommit()));

    expect(array_column(RecordTenantJob::$runs, 'tenant'))->toBe([$this->a->getKey(), $this->a->getKey()])
        ->and(Tenancy::id())->toBe($this->b->getKey());
});
