<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy;

use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\DatabaseRefreshed;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rule;
use UbayedTanvir\LaravelTenancy\Cache\TenantCache;
use UbayedTanvir\LaravelTenancy\Console\AuditCommand;
use UbayedTanvir\LaravelTenancy\Console\FlushCommand;
use UbayedTanvir\LaravelTenancy\Console\InstallCommand;
use UbayedTanvir\LaravelTenancy\Console\RunCommand;
use UbayedTanvir\LaravelTenancy\Contracts\TenantRepository;
use UbayedTanvir\LaravelTenancy\Contracts\TenantResolver;
use UbayedTanvir\LaravelTenancy\Database\EloquentTenantRepository;
use UbayedTanvir\LaravelTenancy\Database\SchemaBlueprintMixin;
use UbayedTanvir\LaravelTenancy\Database\TenantCacheInvalidator;
use UbayedTanvir\LaravelTenancy\Http\Middleware\EnsureTenantMember;
use UbayedTanvir\LaravelTenancy\Http\Middleware\IdentifyTenant;
use UbayedTanvir\LaravelTenancy\Http\Middleware\RecordsCurrentTenant;
use UbayedTanvir\LaravelTenancy\Http\Middleware\RedirectToCurrentTenant;
use UbayedTanvir\LaravelTenancy\Http\Middleware\RenamedTenantAlias;
use UbayedTanvir\LaravelTenancy\Http\Middleware\RequireExplicitSwitch;
use UbayedTanvir\LaravelTenancy\Http\Middleware\RequireTenant;
use UbayedTanvir\LaravelTenancy\Support\TenancySettings;
use UbayedTanvir\LaravelTenancy\Support\TenantBackgroundConnector;
use UbayedTanvir\LaravelTenancy\Support\TenantDeferredCallbacks;
use UbayedTanvir\LaravelTenancy\Support\TenantIncarnations;
use UbayedTanvir\LaravelTenancy\Support\TenantQueueBinder;
use UbayedTanvir\LaravelTenancy\Support\TenantSyncConnector;
use UbayedTanvir\LaravelTenancy\Validation\Rules\ExistsInTenant;
use UbayedTanvir\LaravelTenancy\Validation\Rules\UniqueInTenant;

final class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/tenancy.php', 'tenancy');

        $this->app->singleton(TenancySettings::class);
        $this->app->scoped(TenancyManager::class);

        $this->app->scoped(TenantIncarnations::class);
        $this->app->scoped(EloquentTenantRepository::class);
        $this->app->alias(EloquentTenantRepository::class, TenantRepository::class);

        $this->app->singleton(TenantQueueBinder::class);

        $this->app->scoped(TenantResolver::class, fn (Application $application): TenantResolver => new ResolverFactory($application)->make());

        $this->app->extend(
            DeferredCallbackCollection::class,
            fn (DeferredCallbackCollection $deferredCallbackCollection): TenantDeferredCallbacks => $deferredCallbackCollection instanceof TenantDeferredCallbacks
                ? $deferredCallbackCollection
                : TenantDeferredCallbacks::from($deferredCallbackCollection),
        );
    }

    public function boot(): void
    {
        Blueprint::mixin(new SchemaBlueprintMixin);

        $this->registerMiddlewareAliases();
        $this->registerTenantCacheInvalidation();
        $this->registerQueueHooks();
        $this->registerCacheMacro();
        $this->registerValidationRules();

        if ($this->app->runningInConsole()) {
            $this->publishes(
                [__DIR__.'/../config/tenancy.php' => config_path('tenancy.php')],
                ['tenancy', 'tenancy-config'],
            );

            $this->commands([
                InstallCommand::class,
                AuditCommand::class,
                RunCommand::class,
                FlushCommand::class,
            ]);
        }
    }

    private function registerMiddlewareAliases(): void
    {
        $router = $this->app->make(Router::class);

        $router->aliasMiddleware('tenant.identify', IdentifyTenant::class);
        $router->aliasMiddleware('tenant.required', RequireTenant::class);
        $router->aliasMiddleware('tenant.member', EnsureTenantMember::class);
        $router->aliasMiddleware('tenant.record', RecordsCurrentTenant::class);
        $router->aliasMiddleware('tenant.landing', RedirectToCurrentTenant::class);
        $router->aliasMiddleware('tenant.strict-switch', RequireExplicitSwitch::class);

        // The old name of tenant.identify. It must stay a class: a closure
        // would win over an application's own [tenant] middleware group.
        if (! isset($router->getMiddleware()['tenant'])) {
            $router->aliasMiddleware('tenant', RenamedTenantAlias::class);
        }

        // Resolve the tenant and refuse non-members before route-model
        // binding runs, so an unknown tenant, a tenant the user can't see
        // and its records all answer with the same 404.
        $this->callAfterResolving(HttpKernel::class, function (HttpKernel $httpKernel): void {
            if (! $httpKernel instanceof Kernel) {
                return;
            }

            foreach ([RenamedTenantAlias::class, IdentifyTenant::class, RequireTenant::class, EnsureTenantMember::class] as $middleware) {
                $httpKernel->addToMiddlewarePriorityBefore(SubstituteBindings::class, $middleware);
            }
        });
    }

    private function registerTenantCacheInvalidation(): void
    {
        // migrate:fresh and migrate:refresh reissue tenant keys.
        Event::listen(fn (DatabaseRefreshed $databaseRefreshed) => resolve(TenantIncarnations::class)->refresh());

        $model = config('tenancy.tenant.model');

        if (! \is_string($model) || ! is_subclass_of($model, Model::class)) {
            return;
        }

        $this->app->make(TenantCacheInvalidator::class)->register($model);
    }

    private function registerQueueHooks(): void
    {
        $tenantQueueBinder = $this->app->make(TenantQueueBinder::class);

        Queue::createPayloadUsing(fn (): array => $tenantQueueBinder->payload());
        Queue::before(fn (JobProcessing $jobProcessing) => $tenantQueueBinder->restore($jobProcessing));
        Queue::looping(fn () => $tenantQueueBinder->reset());

        // JobAttempted fires once a job is done, after failed() has run.
        Event::listen(fn (JobAttempted $jobAttempted) => $tenantQueueBinder->finish($jobAttempted));

        Queue::extend('sync', fn (): TenantSyncConnector => new TenantSyncConnector);
        Queue::extend('background', fn (): TenantBackgroundConnector => new TenantBackgroundConnector);
    }

    private function registerCacheMacro(): void
    {
        CacheRepository::macro('tenant', function (): TenantCache {
            /** @var CacheRepository $this */
            $id = resolve(TenancyManager::class)->idOrFail();

            return new TenantCache($this, $id, resolve(TenantIncarnations::class)->cacheVersion($id));
        });
    }

    private function registerValidationRules(): void
    {
        Rule::macro(ExistsInTenant::MACRO, fn (string $table, string $column = 'NULL'): ExistsInTenant => new ExistsInTenant($table, $column));
        Rule::macro(UniqueInTenant::MACRO, fn (string $table, string $column = 'NULL'): UniqueInTenant => new UniqueInTenant($table, $column));
    }
}
