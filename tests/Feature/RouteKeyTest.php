<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use UbayedTanvir\LaravelTenancy\Database\EloquentTenantRepository;
use UbayedTanvir\LaravelTenancy\Exceptions\TenancyException;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Http\Middleware\IdentifyTenant;
use UbayedTanvir\LaravelTenancy\Http\Middleware\RedirectToCurrentTenant;
use UbayedTanvir\LaravelTenancy\Http\Middleware\RequireExplicitSwitch;
use UbayedTanvir\LaravelTenancy\Http\Middleware\RequireTenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\BigintTenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\User;

/*
 * Tenants are looked up by id while the model's own route key is its slug.
 * Tenant A's slug is B's id, so a URL built from the slug would lead to B.
 */
beforeEach(function (): void {
    config(['tenancy.tenant.route_key' => 'id']);

    $this->a = Tenant::query()->create(['slug' => '2']);
    $this->b = Tenant::query()->create(['slug' => 'b']);

    expect($this->b->getKey())->toBe(2);
});

it('builds tenant URLs from the configured route key', function (): void {
    Route::middleware([IdentifyTenant::class, RequireTenant::class])
        ->get('/{tenant}/link', fn (): string => route('tenant.link', absolute: false))
        ->name('tenant.link');

    $this->get('/1/link')->assertOk()->assertSee('/1/link');

    expect(Tenancy::routeKeyName())->toBe('id')
        ->and(Tenancy::routeKeyFor($this->a))->toBe('1');
});

it('keeps the URL default on the configured route key across tenant switches', function (): void {
    Route::middleware([IdentifyTenant::class, RequireTenant::class])
        ->get('/{tenant}/link', fn (): string => Tenancy::runFor($this->b, fn (): string => route('tenant.link', absolute: false)))
        ->name('tenant.link');

    $this->get('/1/link')->assertOk()->assertSee('/2/link');
});

it('redirects to the landing tenant by the configured route key', function (): void {
    config(['tenancy.landing_route' => 'tenant.dash']);

    $user = User::query()->create(['name' => 'U']);
    $user->tenants()->attach($this->a);
    $user->switchTo($this->a);

    Route::get('/{tenant}/dash', fn (): string => 'ok')->name('tenant.dash');
    Route::middleware([RedirectToCurrentTenant::class])->get('/home', fn (): string => 'home');

    $this->actingAs($user)->get('/home')->assertRedirect('/1/dash');
});

it('redirects to the switch confirmation by the configured route key', function (): void {
    config(['tenancy.switch_confirmation_route' => 'tenant.confirm']);

    $user = User::query()->create(['name' => 'U']);
    $user->tenants()->attach([$this->a->getKey(), $this->b->getKey()]);
    $user->switchTo($this->b);

    Route::get('/{tenant}/confirm', fn (): string => 'confirm')->name('tenant.confirm');
    Route::middleware(['web', IdentifyTenant::class, RequireTenant::class, RequireExplicitSwitch::class])
        ->get('/{tenant}/x', fn (): string => 'x');

    $this->actingAs($user)->get('/1/x')->assertRedirect('/1/confirm');
});

it('forgets the cached lookup under the configured route key', function (): void {
    $repository = resolve(EloquentTenantRepository::class);

    expect($repository->findByRouteKey('1')?->getKey())->toBe(1)
        ->and(Cache::has('tenancy:key:1'))->toBeTrue();

    $repository->forget($this->a);

    expect(Cache::has('tenancy:key:1'))->toBeFalse();
});

it('forgets a tenant whose route key is an integer', function (): void {
    config(['tenancy.tenant.route_key' => null]);

    Cache::put('tenancy:key:5', 5);

    resolve(EloquentTenantRepository::class)->forget(new BigintTenant(['id' => 5]));

    expect(Cache::has('tenancy:key:5'))->toBeFalse();
});

it('falls back to the model route key when none is configured', function (): void {
    config(['tenancy.tenant.route_key' => null]);

    expect(Tenancy::routeKeyName())->toBe('slug')
        ->and(Tenancy::routeKeyFor($this->a))->toBe('2');
});

it('refuses to build a URL for a tenant loaded without its route key', function (): void {
    config(['tenancy.tenant.route_key' => 'slug']);

    $partial = Tenant::query()->select('id')->findOrFail($this->a->getKey());

    expect(fn (): string => Tenancy::routeKeyFor($partial))
        ->toThrow(TenancyException::class, 'Tenant [1] has no route key. Load the [slug] column.');
});
