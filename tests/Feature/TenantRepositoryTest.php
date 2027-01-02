<?php

declare(strict_types=1);

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use UbayedTanvir\LaravelTenancy\Contracts\TenantRepository;
use UbayedTanvir\LaravelTenancy\Database\EloquentTenantRepository;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\BigintTenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\UuidTenant;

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
            $this->cacheSeconds = $keyWritten->seconds;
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
        ->filter(fn (array $query): bool => Str::contains($query['query'], [
            DB::getQueryGrammar()->wrap($column).' = ?',
            DB::getQueryGrammar()->wrap($column).' in (',
        ]))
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

    // The database compares the integer column numerically, so `01` matches 1.
    expect(lookUpRouteKey('0'.$tenant->getKey(), 'id'))->toBe([$tenant->getKey(), 1])
        ->and(lookUpRouteKey('0'.$tenant->getKey(), 'id'))->toBe([$tenant->getKey(), 1])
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

describe('route keys the column cannot hold', function (): void {
    // PostgreSQL throws on `where id = 'nope'` against an integer or uuid
    // column, so these must be refused before any query runs.

    it('refuses a value that is not an integer key', function (string $key): void {
        config(['tenancy.tenant.route_key' => 'id']);

        $tenant = Tenant::query()->create(['slug' => 'acme']);

        expect(lookUpRouteKey($key, 'id'))->toBe([null, 0])
            ->and(lookUpRouteKey((string) $tenant->getKey(), 'id'))->toBe([$tenant->getKey(), 1]);
    })->with(['nope', '1.5', '1e3', '-1', ' 1', '0x1']);

    it("doesn't overflow on an integer key too large for the column", function (string $type, string $key): void {
        Schema::create('bigint_tenants', function (Blueprint $blueprint) use ($type): void {
            $blueprint->addColumn($type, 'id')->primary();
            $blueprint->timestamps();
        });

        config(['tenancy.tenant.model' => BigintTenant::class, 'tenancy.tenant.route_key' => null]);

        $tenant = BigintTenant::query()->create(['id' => 7]);

        expect(lookUpRouteKey($key, 'id'))->toBe([null, 1])
            ->and(lookUpRouteKey('7', 'id'))->toBe([$tenant->getKey(), 1]);
    })->with(['smallInteger', 'integer', 'bigInteger'])
        ->with(['32768', '2147483648', '9223372036854775807', '99999999999999999999999']);

    it('refuses a value an integer route key other than the primary key cannot hold', function (string $key): void {
        Schema::create('bigint_tenants', function (Blueprint $blueprint): void {
            $blueprint->integer('id')->primary();
            $blueprint->integer('number')->unique();
            $blueprint->timestamps();
        });

        config(['tenancy.tenant.model' => BigintTenant::class, 'tenancy.tenant.route_key' => 'number']);

        $tenant = BigintTenant::query()->create(['id' => 7, 'number' => 70]);

        // The second lookup also shows that an open transaction still works.
        expect(DB::transaction(fn (): array => [
            lookUpRouteKey($key, 'number')[0],
            lookUpRouteKey('70', 'number')[0],
        ]))->toBe([null, $tenant->getKey()]);
    })->with(['nope', '2147483648', '99999999999999999999999']);

    it('throws any other database error', function (): void {
        // This model has no table here.
        config(['tenancy.tenant.model' => BigintTenant::class, 'tenancy.tenant.route_key' => 'number']);

        // In a savepoint, so the suite's own transaction survives the error.
        expect(fn (): mixed => DB::transaction(fn (): array => lookUpRouteKey('acme')))
            ->toThrow(QueryException::class);
    });

    it('refuses a value that is not valid UTF-8', function (): void {
        $tenant = Tenant::query()->create(['slug' => 'acme']);

        expect(lookUpRouteKey("acme\xff"))->toBe([null, 0])
            ->and(lookUpRouteKey('acme'))->toBe([$tenant->getKey(), 1]);
    });

    it('refuses a value that is not a uuid', function (string $key): void {
        Schema::create('uuid_tenants', function (Blueprint $blueprint): void {
            $blueprint->uuid('id')->primary();
            $blueprint->timestamps();
        });

        config(['tenancy.tenant.model' => UuidTenant::class, 'tenancy.tenant.route_key' => null]);

        $tenant = UuidTenant::query()->create();

        expect(lookUpRouteKey($key, 'id'))->toBe([null, 0])
            ->and(lookUpRouteKey($tenant->getKey(), 'id'))->toBe([$tenant->getKey(), 1]);
    })->with(['nope', 'wp-login.php', '123']);
});

it('reads the cache lifetime from the environment, where it is a string', function (): void {
    config(['tenancy.cache.ttl' => '60']);

    Tenant::query()->create(['slug' => 'acme']);
    lookUpRouteKey('acme');

    expect($this->cacheSeconds)->toBe(60);
});
