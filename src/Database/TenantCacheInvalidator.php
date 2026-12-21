<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Database;

use Illuminate\Database\Eloquent\Model;
use UbayedTanvir\LaravelTenancy\Support\TenantIncarnations;

/**
 * Listens to tenant model events and evicts stale route-key cache entries.
 *
 * A deleted tenant is also retired, so a tenant later created under its
 * key gets its own Cache::tenant() namespace and refuses its jobs.
 */
final readonly class TenantCacheInvalidator
{
    /**
     * @param  class-string<Model>  $model
     */
    public function register(string $model): void
    {
        $model::saved($this->onSave(...));
        $model::deleted($this->onDelete(...));
    }

    private function onSave(Model $model): void
    {
        $routeKeyName = $this->routeKeyName($model);

        $current = $model->getAttribute($routeKeyName);

        if (\is_string($current) || \is_int($current)) {
            $this->repository()->forgetByRouteKey((string) $current);
        }

        $original = $model->getOriginal($routeKeyName);

        if ((\is_string($original) || \is_int($original)) && $original !== $current) {
            $this->repository()->forgetByRouteKey((string) $original);
        }
    }

    private function onDelete(Model $model): void
    {
        $current = $model->getAttribute($this->routeKeyName($model));

        if (\is_string($current) || \is_int($current)) {
            $this->repository()->forgetByRouteKey((string) $current);
        }

        $key = $model->getKey();

        // A soft-deleted tenant still holds its key.
        if (! $model->exists && (\is_int($key) || \is_string($key))) {
            // A delete that is rolled back leaves the tenant, its queued jobs
            // and its cache as they were.
            $model->getConnection()->afterCommit(
                static fn () => resolve(TenantIncarnations::class)->retire($key),
            );
        }
    }

    private function repository(): EloquentTenantRepository
    {
        // Resolved per event: the repository is scoped, this class isn't.
        return resolve(EloquentTenantRepository::class);
    }

    private function routeKeyName(Model $model): string
    {
        $configured = config('tenancy.tenant.route_key');

        return \is_string($configured) && $configured !== ''
            ? $configured
            : $model->getRouteKeyName();
    }
}
