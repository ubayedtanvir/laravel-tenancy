<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Support;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Tells a tenant apart from an earlier tenant that had the same key.
 *
 * A tenant's incarnation changes when it is deleted, so a tenant later
 * created under the same key starts with an empty Cache::tenant() and
 * doesn't run the deleted tenant's queued jobs. The generation changes
 * when the database is refreshed, dropping every cached tenant lookup
 * and Cache::tenant() value at once.
 *
 * Both stay unset until they first change, so cache keys and job
 * payloads are unchanged for tenants whose key was never reused.
 *
 * @internal
 */
final class TenantIncarnations
{
    private const string GENERATION = 'tenancy:generation';

    /**
     * @var array<string, string|null>
     */
    private array $memo = [];

    public function generation(): ?string
    {
        return $this->read(self::GENERATION);
    }

    public function of(int|string $id): ?string
    {
        return $this->read($this->incarnationKey($id));
    }

    /**
     * The version of the tenant's Cache::tenant() namespace.
     */
    public function cacheVersion(int|string $id): ?string
    {
        $generation = $this->generation();
        $incarnation = $this->of($id);

        return $generation === null && $incarnation === null
            ? null
            : $generation.'.'.$incarnation;
    }

    public function retire(int|string $id): void
    {
        $this->renew($this->incarnationKey($id));
    }

    public function refresh(): void
    {
        $this->renew(self::GENERATION);
    }

    private function read(string $key): ?string
    {
        if (! \array_key_exists($key, $this->memo)) {
            $value = $this->store()->get($key);

            $this->memo[$key] = \is_string($value) ? $value : null;
        }

        return $this->memo[$key];
    }

    private function renew(string $key): void
    {
        $this->store()->forever($key, $this->memo[$key] = Str::random(32));
    }

    private function incarnationKey(int|string $id): string
    {
        return 'tenancy:incarnation:'.rawurlencode((string) $id);
    }

    private function store(): Repository
    {
        $store = config('tenancy.cache.store');

        return Cache::store(\is_string($store) ? $store : null);
    }
}
