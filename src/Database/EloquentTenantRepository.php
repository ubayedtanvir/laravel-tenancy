<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Database;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;
use UbayedTanvir\LaravelTenancy\Contracts\TenantRepository;
use UbayedTanvir\LaravelTenancy\Exceptions\TenancyException;
use UbayedTanvir\LaravelTenancy\Support\TenantIncarnations;
use UbayedTanvir\LaravelTenancy\TenancyManager;

/**
 * Eloquent-backed tenant repository with route-key caching.
 *
 * Only a tenant's own route key is cached, never a miss, and a cached
 * tenant is checked against the database before it is returned.
 */
final class EloquentTenantRepository implements TenantRepository
{
    /**
     * Longer route keys are refused before any query or cache write.
     */
    public const int MAX_ROUTE_KEY_LENGTH = 255;

    /**
     * PostgreSQL's errors for a number too large for its column, and for
     * text in a column of another type.
     */
    private const array INVALID_VALUE_ERRORS = ['22003', '22P02'];

    /**
     * @var array<string, IsTenant|null>
     */
    private array $memo = [];

    public function __construct(private readonly TenantIncarnations $tenantIncarnations) {}

    public function findByRouteKey(string $key): ?IsTenant
    {
        if (mb_strlen($key) > self::MAX_ROUTE_KEY_LENGTH || ! mb_check_encoding($key, 'UTF-8')) {
            return null;
        }

        if (\array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }

        return $this->memo[$key] = $this->fromCache($key) ?? $this->lookUp($key);
    }

    public function findByKey(int|string $id): ?IsTenant
    {
        $tenant = TenantColumn::model()->newQuery()->whereKey($id)->first();

        return $tenant instanceof IsTenant ? $tenant : null;
    }

    public function forget(IsTenant $isTenant): void
    {
        $this->forgetByRouteKey($this->tenancyManager()->routeKeyFor($isTenant));
    }

    public function forgetByRouteKey(string $key): void
    {
        unset($this->memo[$key]);

        $this->store()
            ->forget($this->cacheKey($key));
    }

    private function fromCache(string $key): ?IsTenant
    {
        $id = $this->store()->get($this->cacheKey($key));

        if (! \is_int($id) && ! \is_string($id)) {
            return null;
        }

        $tenant = $this->findByKey($id);

        if ($tenant instanceof IsTenant && $this->isOwnRouteKey($tenant, $key)) {
            return $tenant;
        }

        // Deleted, re-keyed or replaced since it was cached.
        $this->store()->forget($this->cacheKey($key));

        return null;
    }

    private function lookUp(string $key): ?IsTenant
    {
        $tenant = $this->firstByRouteKey($key);

        if (! $tenant instanceof IsTenant) {
            return null;
        }

        // The database may also match `01` or `ACME`; cache only the
        // tenant's own spelling, so clients can't add entries at will.
        if ($this->isOwnRouteKey($tenant, $key)) {
            $this->store()->put($this->cacheKey($key), $tenant->getKey(), $this->ttl());
        }

        return $tenant;
    }

    /**
     * A value the column can't hold belongs to no tenant. The savepoint keeps
     * PostgreSQL's error from aborting a transaction that is already open.
     */
    private function firstByRouteKey(string $key): mixed
    {
        try {
            return TenantColumn::model()->newQuery()->withSavepointIfNeeded(
                fn (): mixed => $this->routeKeyQuery($key)?->first(),
            );
        } catch (QueryException $queryException) {
            throw_unless(\in_array($queryException->getCode(), self::INVALID_VALUE_ERRORS, strict: true), $queryException);

            return null;
        }
    }

    /**
     * Query the tenant as route-model binding would, or null for a value the
     * column can't hold: PostgreSQL throws on `where id = 'nope'`.
     */
    private function routeKeyQuery(string $key): ?Builder
    {
        $model = TenantColumn::model();
        $column = $this->tenancyManager()->routeKeyName();

        if ($column === $model->getKeyName() && $model->getKeyType() === 'int') {
            // An array puts the integer in the SQL itself. PostgreSQL throws on
            // a bound value larger than an `integer` column can hold.
            return ctype_digit($key) ? $model->newQuery()->whereKey([(int) $key]) : null;
        }

        try {
            return $model->resolveRouteBindingQuery($model->newQuery(), $key, $column);
        } catch (ModelNotFoundException) {
            return null;   // not a valid uuid or ulid
        }
    }

    private function isOwnRouteKey(IsTenant $isTenant, string $key): bool
    {
        try {
            return $this->tenancyManager()->routeKeyFor($isTenant) === $key;
        } catch (TenancyException) {
            return false;   // its route key was cleared
        }
    }

    private function cacheKey(string $key): string
    {
        $generation = $this->tenantIncarnations->generation();

        return 'tenancy:key:'.($generation === null ? '' : $generation.':').hash('xxh128', $key);
    }

    private function tenancyManager(): TenancyManager
    {
        return resolve(TenancyManager::class);
    }

    private function store(): Repository
    {
        $store = config('tenancy.cache.store');

        return Cache::store(\is_string($store) ? $store : null);
    }

    private function ttl(): int
    {
        $ttl = config('tenancy.cache.ttl', 3600);

        return is_numeric($ttl) ? (int) $ttl : 3600;
    }
}
