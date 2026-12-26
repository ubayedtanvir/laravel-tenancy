<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy;

use Closure;
use Illuminate\Broadcasting\PendingBroadcast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Traits\Macroable;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;
use UbayedTanvir\LaravelTenancy\Events\CrossTenantAccessGranted;
use UbayedTanvir\LaravelTenancy\Events\TenancyEnded;
use UbayedTanvir\LaravelTenancy\Events\TenancyInitialized;
use UbayedTanvir\LaravelTenancy\Exceptions\TenancyException;
use UbayedTanvir\LaravelTenancy\Exceptions\TenantContextMissing;
use UbayedTanvir\LaravelTenancy\Support\TenancySettings;
use UbayedTanvir\LaravelTenancy\Support\TenantIdentity;
use UbayedTanvir\LaravelTenancy\Support\TenantSwitch;
use UbayedTanvir\LaravelTenancy\Support\TerminatingCallbacks;

final class TenancyManager
{
    use Macroable;

    private ?IsTenant $isTenant = null;

    private int $crossTenantDepth = 0;

    public function __construct(private readonly TenancySettings $tenancySettings) {}

    public function initialize(IsTenant $isTenant): void
    {
        if ($this->isTenant instanceof IsTenant
            && (string) $this->isTenant->getKey() === (string) $isTenant->getKey()
        ) {
            return;
        }

        if ($this->isTenant instanceof IsTenant) {
            $this->end();
        }

        $this->isTenant = $isTenant;

        Context::add('tenant_id', $isTenant->getKey());

        $this->syncUrlDefault();

        event(new TenancyInitialized($isTenant));
    }

    public function end(): void
    {
        if (! $this->isTenant instanceof IsTenant) {
            return;
        }

        $previous = $this->isTenant;
        $this->isTenant = null;

        Context::forget('tenant_id');

        $this->syncUrlDefault();

        event(new TenancyEnded($previous));
    }

    public function initialized(): bool
    {
        return $this->isTenant instanceof IsTenant;
    }

    public function current(): ?IsTenant
    {
        return $this->isTenant;
    }

    public function currentOrFail(): IsTenant
    {
        return $this->isTenant ?? throw TenantContextMissing::forOperation('currentOrFail');
    }

    public function id(): int|string|null
    {
        return $this->isTenant?->getKey();
    }

    public function idOrFail(): int|string
    {
        return $this->currentOrFail()->getKey();
    }

    public function is(IsTenant|int|string $tenant): bool
    {
        if (! $this->isTenant instanceof IsTenant) {
            return false;
        }

        if ($tenant instanceof IsTenant) {
            return TenantIdentity::same($this->isTenant, $tenant);
        }

        return (string) $this->isTenant->getKey() === (string) $tenant;
    }

    public function strictModeEnabled(): bool
    {
        return config()->boolean('tenancy.strict', default: true);
    }

    public function crossTenantEnabled(): bool
    {
        return $this->crossTenantDepth > 0;
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function crossTenant(Closure $callback): mixed
    {
        event(new CrossTenantAccessGranted($this->isTenant));

        $this->crossTenantDepth++;

        try {
            return $callback();
        } finally {
            $this->crossTenantDepth--;
        }
    }

    /**
     * Run the callback as the given tenant, then restore the previous one.
     *
     * Work the callback leaves for later (defer(), terminating callbacks,
     * after-response dispatches) runs as this tenant too. Pending dispatches
     * and broadcasts it returns, directly or in an array or Collection, are
     * sent before the previous tenant is restored, and come back as null.
     *
     * @template TReturn
     *
     * @param  Closure(IsTenant): TReturn  $callback
     * @return (TReturn is PendingDispatch|PendingBroadcast ? null : TReturn)
     */
    public function runFor(IsTenant $isTenant, Closure $callback): mixed
    {
        return $this->runWithin($isTenant, fn (): mixed => $callback($isTenant));
    }

    /**
     * Run the callback in the given tenant context (or with no tenant),
     * isolated from any enclosing crossTenant(), then restore the previous
     * context.
     *
     * @internal
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return (TReturn is PendingDispatch|PendingBroadcast ? null : TReturn)
     */
    public function runWithin(?IsTenant $isTenant, Closure $callback): mixed
    {
        $previous = $this->isTenant;
        $previousDepth = $this->crossTenantDepth;
        $terminating = TerminatingCallbacks::count();

        $this->crossTenantDepth = 0;

        try {
            $isTenant instanceof IsTenant ? $this->initialize($isTenant) : $this->end();

            $result = $callback();
            $released = $this->withoutPendingWork($result);

            // Dropping the last reference to a returned pending dispatch or
            // broadcast sends it now, while this tenant is still bound.
            unset($result);

            return $released;
        } finally {
            TerminatingCallbacks::bindSince($terminating, $isTenant);

            $previous instanceof IsTenant ? $this->initialize($previous) : $this->end();

            $this->crossTenantDepth = $previousDepth;
        }
    }

    /**
     * Wrap a callback so it runs in the tenant context bound right now.
     *
     * @internal
     */
    public function bind(callable $callback): Closure
    {
        $isTenant = $this->isTenant;

        return static fn (mixed ...$arguments): mixed => resolve(self::class)
            ->runWithin($isTenant, static fn (): mixed => $callback(...$arguments));
    }

    /**
     * Replace pending dispatches and broadcasts, top-level or directly inside
     * an array or Collection, with null.
     */
    private function withoutPendingWork(mixed $result): mixed
    {
        if ($this->isPendingWork($result)) {
            return null;
        }

        if (\is_array($result)) {
            return array_map(fn (mixed $value): mixed => $this->isPendingWork($value) ? null : $value, $result);
        }

        if ($result instanceof Collection) {
            return $result->map(fn (mixed $value): mixed => $this->isPendingWork($value) ? null : $value);
        }

        return $result;
    }

    private function isPendingWork(mixed $value): bool
    {
        return $value instanceof PendingDispatch || $value instanceof PendingBroadcast;
    }

    /**
     * Keep the tenant URL default, when one is set, pointing at the bound
     * tenant. Without one (console, jobs) route() still needs the parameter.
     */
    private function syncUrlDefault(): void
    {
        $parameter = config('tenancy.route_parameter', 'tenant');
        $parameter = \is_string($parameter) ? $parameter : 'tenant';

        if (! \array_key_exists($parameter, URL::getDefaultParameters())) {
            return;
        }

        URL::defaults([$parameter => $this->isTenant instanceof IsTenant ? $this->routeKeyFor($this->isTenant) : null]);
    }

    public function foreignKeyFor(Model $model): string
    {
        if (method_exists($model, 'getTenantForeignKey')) {
            $column = $model->getTenantForeignKey();

            if (\is_string($column) && $column !== '') {
                return $column;
            }
        }

        return $this->foreignKey();
    }

    /**
     * @param  Closure(IsTenant): void  $callback
     */
    public function each(Closure $callback, int $chunk = 100): void
    {
        $model = $this->tenantModel();

        $model->newQuery()
            ->orderBy($model->getKeyName())
            ->chunkById(count: $chunk, callback: function (mixed $tenants) use ($callback): void {
                foreach ($tenants as $tenant) {
                    /** @var IsTenant $tenant */
                    $this->runFor($tenant, $callback);
                }
            });
    }

    /**
     * @param  Closure(Request): (IsTenant|null)  $callback
     */
    public function resolveUsing(Closure $callback): void
    {
        $this->tenancySettings->resolver = $callback;
    }

    /**
     * @return (Closure(Request): (IsTenant|null))|null
     */
    public function customResolver(): ?Closure
    {
        return $this->tenancySettings->resolver;
    }

    /**
     * Override the 'tenancy.queue.tenant_aware' config value at runtime.
     */
    public function shouldQueueBeTenantAware(bool $value = true): void
    {
        $this->tenancySettings->queueTenantAware = $value;
    }

    public function queueTenantAware(): bool
    {
        return $this->tenancySettings->queueTenantAware ?? config()->boolean('tenancy.queue.tenant_aware', default: true);
    }

    /**
     * Confirm the session's switch to a tenant, the current one by default,
     * so tenant.strict-switch lets its requests through.
     */
    public function confirmSwitch(?IsTenant $isTenant = null): void
    {
        TenantSwitch::confirm(request()->session(), $isTenant ?? $this->currentOrFail());
    }

    /**
     * Get the column that identifies a tenant in URLs and headers.
     */
    public function routeKeyName(): string
    {
        return $this->configuredRouteKeyName() ?? $this->tenantModel()->getRouteKeyName();
    }

    /**
     * Get the value that identifies the given tenant in URLs and headers.
     *
     * Read from tenancy.tenant.route_key, the column tenants are looked up
     * by, so a URL built for a tenant always resolves back to that tenant.
     */
    public function routeKeyFor(IsTenant $isTenant): string
    {
        $value = $isTenant instanceof Model
            ? $isTenant->getAttribute($this->configuredRouteKeyName() ?? $isTenant->getRouteKeyName())
            : $isTenant->getRouteKey();

        if (! \is_int($value) && ! \is_string($value)) {
            throw new TenancyException(\sprintf(
                'Tenant [%s] has no route key. Load the [%s] column.',
                $isTenant->getKey(),
                $this->configuredRouteKeyName() ?? $isTenant->getRouteKeyName(),
            ));
        }

        return (string) $value;
    }

    private function configuredRouteKeyName(): ?string
    {
        $configured = config('tenancy.tenant.route_key');

        return \is_string($configured) && $configured !== '' ? $configured : null;
    }

    public function foreignKey(): string
    {
        $configured = config('tenancy.tenant.foreign_key');

        if (\is_string($configured) && $configured !== '') {
            return $configured;
        }

        return $this->tenantModel()->getForeignKey();
    }

    /**
     * @internal
     */
    public function tenantModel(): Model
    {
        $class = config('tenancy.tenant.model');

        throw_if(
            ! \is_string($class) || ! is_subclass_of($class, Model::class),
            TenantContextMissing::class,
            'No tenant model configured. Set tenancy.tenant.model (run `php artisan tenancy:install`).'
        );

        return new $class;
    }
}
