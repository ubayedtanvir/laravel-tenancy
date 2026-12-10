<?php

declare(strict_types=1);

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use UbayedTanvir\LaravelTenancy\Contracts\TenantRepository;
use UbayedTanvir\LaravelTenancy\Database\EloquentTenantRepository;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;

/*
 * The repository caches route key => tenant id. Only a tenant's own route
 * key is cached, misses aren't, and a cached id is checked against the
 * database before its tenant is returned.
 */

beforeEach(function (): void {
    $this->cacheWrites = [];

    Event::listen(function (KeyWritten $keyWritten): void {
        if (str_starts_with($keyWritten->key, 'tenancy:key:')) {
            $this->cacheWrites[] = $keyWritten->key;
        }
    });
});

/**
 * Look the key up in a fresh repository, as a new request would, and
 * return the tenant id and the number of route-key queries it ran.
 *
 * @return array{0: int|string|null, 1: int}
 */
function lookUpRouteKey(string $key, string $column = 'slug'): array
{
    app()->forgetScopedInstances();

    DB::flushQueryLog();
    DB::enableQueryLog();

    $tenant = resolve(TenantRepository::class)->findByRouteKey($key);

    $queries = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains($query['query'], '"'.$column.'" = ?'))
        ->count();

    DB::disableQueryLog();

    return [$tenant?->getKey(), $queries];
}

it('caches a tenant by its route key', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'acme']);

    expect(lookUpRouteKey('acme'))->toBe([$tenant->getKey(), 1])
        ->and(lookUpRouteKey('acme'))->toBe([$tenant->getKey(), 0])
        ->and($this->cacheWrites)->toHaveCount(1);
});

it("doesn't cache a miss", function (): void {
    expect(lookUpRouteKey('ghost'))->toBe([null, 1])
        ->and($this->cacheWrites)->toBe([]);

    $tenant = Tenant::query()->create(['slug' => 'ghost']);

    expect(lookUpRouteKey('ghost'))->toBe([$tenant->getKey(), 1]);
});

it('caches only the spelling of the route key the tenant has', function (): void {
    config(['tenancy.tenant.route_key' => 'id']);

    $tenant = Tenant::query()->create(['slug' => 'acme']);

    // SQLite compares the integer column numerically, so `01` matches 1.
    expect(lookUpRouteKey('01', 'id'))->toBe([$tenant->getKey(), 1])
        ->and(lookUpRouteKey('01', 'id'))->toBe([$tenant->getKey(), 1])
        ->and($this->cacheWrites)->toBe([]);

    expect(lookUpRouteKey((string) $tenant->getKey(), 'id'))->toBe([$tenant->getKey(), 1])
        ->and($this->cacheWrites)->toHaveCount(1);
});

it('refuses route keys longer than 255 characters before any query or cache write', function (): void {
    $tenant = Tenant::query()->create(['slug' => str_repeat('a', 255)]);

    expect(lookUpRouteKey(str_repeat('a', 255)))->toBe([$tenant->getKey(), 1])
        ->and(lookUpRouteKey(str_repeat('a', 256)))->toBe([null, 0])
        ->and(lookUpRouteKey(str_repeat('é', 256)))->toBe([null, 0])
        ->and($this->cacheWrites)->toHaveCount(1);
});

it('forgets a cached key', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'acme']);

    lookUpRouteKey('acme');

    resolve(TenantRepository::class)->forget($tenant);

    expect(lookUpRouteKey('acme'))->toBe([$tenant->getKey(), 1]);
});

it('invalidates both keys when a tenant is renamed', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'old']);

    lookUpRouteKey('old');
    lookUpRouteKey('new');

    $tenant->update(['slug' => 'new']);

    expect(lookUpRouteKey('old'))->toBe([null, 1])
        ->and(lookUpRouteKey('new'))->toBe([$tenant->getKey(), 1]);
});

it('invalidates the cache when a tenant is deleted', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'acme']);
    $tenantRepository = resolve(EloquentTenantRepository::class);

    $tenantRepository->findByRouteKey('acme');

    $tenant->delete();

    expect($tenantRepository->findByRouteKey('acme'))->toBeNull();
});

it('drops a cached tenant deleted behind its back and finds its replacement', function (): void {
    $old = Tenant::query()->create(['slug' => 'acme']);

    lookUpRouteKey('acme');

    Tenant::query()->whereKey($old->getKey())->delete();
    $new = Tenant::query()->create(['slug' => 'acme']);

    expect($new->getKey())->not->toBe($old->getKey())
        ->and(lookUpRouteKey('acme'))->toBe([$new->getKey(), 1])
        ->and(lookUpRouteKey('acme'))->toBe([$new->getKey(), 0]);
});

it('drops a cached tenant renamed behind its back', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'acme']);

    lookUpRouteKey('acme');

    Tenant::query()->whereKey($tenant->getKey())->update(['slug' => 'other']);

    expect(lookUpRouteKey('acme'))->toBe([null, 1])
        ->and(lookUpRouteKey('other'))->toBe([$tenant->getKey(), 1]);
});
