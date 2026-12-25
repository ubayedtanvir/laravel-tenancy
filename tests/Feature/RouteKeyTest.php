<?php

declare(strict_types=1);

use Illuminate\Cache\Events\ForgettingKey;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Event;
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

    $this->a = Tenant::query()->create(['slug' => 'a']);
    $this->b = Tenant::query()->create(['slug' => 'b']);

    $this->a->update(['slug' => (string) $this->b->getKey()]);
});

it('builds tenant URLs from the configured route key', function (): void {
    Route::middleware([IdentifyTenant::class, RequireTenant::class])
        ->get('/{tenant}/link', fn (): string => route('tenant.link', absolute: false))
        ->name('tenant.link');

    $this->get("/{$this->a->getKey()}/link")->assertOk()->assertSee("/{$this->a->getKey()}/link");

    expect(Tenancy::routeKeyName())->toBe('id')
        ->and(Tenancy::routeKeyFor($this->a))->toBe((string) $this->a->getKey());
});

it('keeps the URL default on the configured route key across tenant switches', function (): void {
    Route::middleware([IdentifyTenant::class, RequireTenant::class])
        ->get('/{tenant}/link', fn (): string => Tenancy::runFor($this->b, fn (): string => route('tenant.link', absolute: false)))
        ->name('tenant.link');

    $this->get("/{$this->a->getKey()}/link")->assertOk()->assertSee("/{$this->b->getKey()}/link");
});

it('redirects to the landing tenant by the configured route key', function (): void {
    config(['tenancy.landing_route' => 'tenant.dash']);

    $user = User::query()->create(['name' => 'U']);
    $user->tenants()->attach($this->a);
    $user->switchTo($this->a);

    Route::get('/{tenant}/dash', fn (): string => 'ok')->name('tenant.dash');
    Route::middleware([RedirectToCurrentTenant::class])->get('/home', fn (): string => 'home');

    $this->actingAs($user)->get('/home')->assertRedirect("/{$this->a->getKey()}/dash");
});

it('redirects to the switch confirmation by the configured route key', function (): void {
    config(['tenancy.switch_confirmation_route' => 'tenant.confirm']);

    $user = User::query()->create(['name' => 'U']);
    $user->tenants()->attach([$this->a->getKey(), $this->b->getKey()]);
    $user->switchTo($this->b);

    Route::get('/{tenant}/confirm', fn (): string => 'confirm')->name('tenant.confirm');
    Route::middleware(['web', IdentifyTenant::class, RequireTenant::class, RequireExplicitSwitch::class])
        ->get('/{tenant}/x', fn (): string => 'x');

    $this->actingAs($user)->get("/{$this->a->getKey()}/x")->assertRedirect("/{$this->a->getKey()}/confirm");
});

it('forgets the cached lookup under the configured route key', function (): void {
    $written = [];
    $forgotten = [];

    Event::listen(function (KeyWritten $keyWritten) use (&$written): void {
        $written[] = $keyWritten->key;
    });
    Event::listen(function (ForgettingKey $forgettingKey) use (&$forgotten): void {
        $forgotten[] = $forgettingKey->key;
    });

    $repository = resolve(EloquentTenantRepository::class);

    expect($repository->findByRouteKey((string) $this->a->getKey())?->getKey())->toBe($this->a->getKey());

    $repository->forget($this->a);

    expect($written)->toHaveCount(1)
        ->and($forgotten)->toBe($written);
});

it('forgets a tenant whose route key is an integer', function (): void {
    config(['tenancy.tenant.route_key' => null]);

    $forgotten = [];

    Event::listen(function (ForgettingKey $forgettingKey) use (&$forgotten): void {
        $forgotten[] = $forgettingKey->key;
    });

    resolve(EloquentTenantRepository::class)->forget(new BigintTenant(['id' => 5]));

    expect($forgotten)->toHaveCount(1);
});

it('falls back to the model route key when none is configured', function (): void {
    config(['tenancy.tenant.route_key' => null]);

    expect(Tenancy::routeKeyName())->toBe('slug')
        ->and(Tenancy::routeKeyFor($this->a))->toBe((string) $this->b->getKey());
});

it('refuses to build a URL for a tenant loaded without its route key', function (): void {
    config(['tenancy.tenant.route_key' => 'slug']);

    $partial = Tenant::query()->select('id')->findOrFail($this->a->getKey());

    expect(fn (): string => Tenancy::routeKeyFor($partial))
        ->toThrow(TenancyException::class, "Tenant [{$this->a->getKey()}] has no route key. Load the [slug] column.");
});
