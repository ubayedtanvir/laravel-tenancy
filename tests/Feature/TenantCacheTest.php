<?php

declare(strict_types=1);

use Illuminate\Database\Events\DatabaseRefreshed;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use UbayedTanvir\LaravelTenancy\Cache\TenantCache;
use UbayedTanvir\LaravelTenancy\Contracts\TenantRepository;
use UbayedTanvir\LaravelTenancy\Database\TenantCacheInvalidator;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\SoftDeletingTenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;

/*
 * Cache::tenant() gives every tenant its own namespace, including a tenant
 * created later under a deleted tenant's key, and a refreshed database
 * starts every tenant's cache afresh.
 */

beforeEach(function (): void {
    // As in an app whose database was never refreshed.
    Cache::forget('tenancy:generation');
    startNewRequest();
});

/**
 * Drop per-request state, as a new request or queued job would.
 */
function startNewRequest(): void
{
    app()->forgetScopedInstances();
    Facade::clearResolvedInstances();
}

function slugLookups(string $slug): int
{
    startNewRequest();

    DB::flushQueryLog();
    DB::enableQueryLog();

    resolve(TenantRepository::class)->findByRouteKey($slug);

    $count = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains($query['query'], DB::getQueryGrammar()->wrap('slug').' = ?'))
        ->count();

    DB::disableQueryLog();

    return $count;
}

it('keeps the keys of integer and plain string tenant ids', function (): void {
    new TenantCache(Cache::store(), 7)->put('kpi', 1);
    new TenantCache(Cache::store(), 'acme-1')->put('kpi', 2);

    expect(Cache::get('tenant:7:kpi'))->toBe(1)
        ->and(Cache::get('tenant:acme-1:kpi'))->toBe(2);
});

it("doesn't share keys between tenant ids that contain a colon", function (): void {
    $acme = new TenantCache(Cache::store(), 'acme');
    $acmeX = new TenantCache(Cache::store(), 'acme:x');

    $acme->put('x:secret', 'acme');
    $acmeX->put('token', 'acme:x');

    expect($acmeX->get('secret'))->toBeNull()
        ->and($acme->get('x:token'))->toBeNull()
        ->and($acme->get('x:secret'))->toBe('acme')
        ->and($acmeX->get('token'))->toBe('acme:x');
});

it("doesn't share keys between a tenant and a versioned tenant id", function (): void {
    new TenantCache(Cache::store(), 'acme', 'v1')->put('secret', 'versioned');

    expect(new TenantCache(Cache::store(), 'acme@v1')->get('secret'))->toBeNull();
});

it("doesn't give a tenant created under a deleted tenant's key the old cache", function (): void {
    $old = Tenant::query()->create(['id' => 7, 'slug' => 'acme']);

    Tenancy::runFor($old, fn () => Cache::tenant()->put('secret', 'old'));

    $old->delete();
    $new = Tenant::query()->create(['id' => 7, 'slug' => 'acme']);

    expect(Tenancy::runFor($new, fn () => Cache::tenant()->get('secret')))->toBeNull();

    // In a later request too.
    startNewRequest();

    expect(Tenancy::runFor($new, fn () => Cache::tenant()->get('secret')))->toBeNull();

    Tenancy::runFor($new, fn () => Cache::tenant()->put('secret', 'new'));

    startNewRequest();

    expect(Tenancy::runFor($new, fn () => Cache::tenant()->get('secret')))->toBe('new');
});

it('keeps the cache of a tenant whose delete is rolled back', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'acme']);

    Tenancy::runFor($tenant, fn () => Cache::tenant()->put('kpi', 42));

    rescue(fn () => DB::transaction(function () use ($tenant): void {
        $tenant->delete();

        throw new RuntimeException('roll back');
    }), report: false);

    startNewRequest();

    $tenant = Tenant::query()->where('slug', 'acme')->sole();

    expect(Tenancy::runFor($tenant, fn () => Cache::tenant()->get('kpi')))->toBe(42);
});

it("drops a deleted tenant's cache once the delete is committed", function (): void {
    $old = Tenant::query()->create(['id' => 7, 'slug' => 'acme']);

    Tenancy::runFor($old, fn () => Cache::tenant()->put('secret', 'old'));

    DB::transaction(fn () => $old->delete());
    $new = Tenant::query()->create(['id' => 7, 'slug' => 'acme']);

    startNewRequest();

    expect(Tenancy::runFor($new, fn () => Cache::tenant()->get('secret')))->toBeNull();
});

it('keeps the cache of a trashed tenant and drops it once the tenant is force deleted', function (): void {
    Schema::table('tenants', fn (Blueprint $blueprint) => $blueprint->softDeletes());
    config(['tenancy.tenant.model' => SoftDeletingTenant::class]);
    resolve(TenantCacheInvalidator::class)->register(SoftDeletingTenant::class);

    $tenant = SoftDeletingTenant::query()->create(['slug' => 'acme']);

    Tenancy::runFor($tenant, fn () => Cache::tenant()->put('kpi', 42));

    $tenant->delete();
    $tenant->restore();
    startNewRequest();

    expect(Tenancy::runFor($tenant, fn () => Cache::tenant()->get('kpi')))->toBe(42);

    $tenant->forceDelete();
    startNewRequest();

    expect(Tenancy::runFor($tenant, fn () => Cache::tenant()->get('kpi')))->toBeNull();
});

it('keeps the cache of a tenant that is only updated', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'acme']);

    Tenancy::runFor($tenant, fn () => Cache::tenant()->put('kpi', 42));

    $tenant->update(['slug' => 'renamed']);
    startNewRequest();

    expect(Tenancy::runFor($tenant, fn () => Cache::tenant()->get('kpi')))->toBe(42);
});

it('starts every tenant cache afresh when the database is refreshed', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'acme']);

    Tenancy::runFor($tenant, fn () => Cache::tenant()->put('kpi', 42));
    expect(slugLookups('acme'))->toBe(1)
        ->and(slugLookups('acme'))->toBe(0);

    event(new DatabaseRefreshed);

    expect(Tenancy::runFor($tenant, fn () => Cache::tenant()->get('kpi')))->toBeNull()
        ->and(slugLookups('acme'))->toBe(1)
        ->and(slugLookups('acme'))->toBe(0);
});

it('flushes tenant caches on tenancy:flush and leaves the rest of the cache alone', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'acme']);

    Cache::put('global', 'kept');
    Tenancy::runFor($tenant, fn () => Cache::tenant()->put('kpi', 42));
    slugLookups('acme');

    expect(Artisan::call('tenancy:flush'))->toBe(0);

    startNewRequest();

    expect(Tenancy::runFor($tenant, fn () => Cache::tenant()->get('kpi')))->toBeNull()
        ->and(slugLookups('acme'))->toBe(1)
        ->and(Cache::get('global'))->toBe('kept');
});
