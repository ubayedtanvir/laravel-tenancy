<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Http\Middleware\EnsureTenantMember;
use UbayedTanvir\LaravelTenancy\Http\Middleware\IdentifyTenant;
use UbayedTanvir\LaravelTenancy\Http\Middleware\RecordsCurrentTenant;
use UbayedTanvir\LaravelTenancy\Http\Middleware\RequireExplicitSwitch;
use UbayedTanvir\LaravelTenancy\Http\Middleware\RequireTenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\User;

beforeEach(function (): void {
    config(['tenancy.switch_confirmation_route' => 'tenant.switch.confirm']);

    $this->a = Tenant::query()->create(['slug' => 'a']);
    $this->b = Tenant::query()->create(['slug' => 'b']);
    $this->user = User::query()->create(['name' => 'U']);
    $this->user->tenants()->attach([$this->a->getKey(), $this->b->getKey()]);
    $this->user->switchTo($this->a);

    $tenant = ['web', IdentifyTenant::class, RequireTenant::class, EnsureTenantMember::class, RecordsCurrentTenant::class];

    Route::middleware($tenant)->group(function (): void {
        Route::get('/{tenant}/switch', fn (): string => 'confirm screen')->name('tenant.switch.confirm');
        Route::post('/{tenant}/switch', function (): string {
            Tenancy::confirmSwitch();

            return 'confirmed';
        });
        Route::get('/{tenant}/dashboard', fn (): string => 'dashboard');
        Route::post('/{tenant}/teams/{team}/switch', function (Tenant $tenant, Tenant $team): string {
            Tenancy::confirmSwitch($team);

            return 'switched';
        });

        Route::middleware(RequireExplicitSwitch::class)->group(function (): void {
            Route::get('/{tenant}/invoices', fn (): string => 'invoices');
            Route::post('/{tenant}/invoices', fn (): string => 'stored');
            Route::get('/{tenant}/invoices/create', fn (): string => 'invoice form');
            Route::match(['put', 'patch', 'delete'], '/{tenant}/invoices/1', fn (): string => 'changed');
        });
    });

    Route::middleware('web')->post('/teams/{team}/switch', function (Tenant $team): string {
        Tenancy::confirmSwitch($team);

        return 'switched';
    });
});

it('lets the session through for the tenant it started in', function (): void {
    $this->actingAs($this->user)->get('/a/invoices')->assertOk()->assertSee('invoices');
    $this->post('/a/invoices')->assertOk()->assertSee('stored');
});

it('keeps redirecting a retry until the switch is confirmed', function (): void {
    $this->actingAs($this->user)->get('/b/invoices')->assertRedirect('/b/switch');

    // The redirected GET made b the landing preference.
    expect($this->user->fresh()?->currentTenantIs($this->b))->toBeTrue();

    $this->get('/b/invoices')->assertRedirect('/b/switch');
    $this->post('/b/invoices')->assertRedirect('/b/switch');
});

it('does not count a visit to another route of the tenant as confirming', function (): void {
    $this->actingAs($this->user)->get('/b/dashboard')->assertOk();

    expect($this->user->fresh()?->currentTenantIs($this->b))->toBeTrue();

    $this->get('/b/invoices')->assertRedirect('/b/switch');
    $this->post('/b/invoices')->assertRedirect('/b/switch');
});

it('lets GET and POST through once the switch is confirmed', function (): void {
    $this->actingAs($this->user)->get('/b/invoices')->assertRedirect('/b/switch');

    $this->post('/b/switch')->assertOk()->assertSee('confirmed');

    $this->get('/b/invoices')->assertOk()->assertSee('invoices');
    $this->post('/b/invoices')->assertOk()->assertSee('stored');
});

it('asks again when going back to the previous tenant', function (): void {
    $this->actingAs($this->user)->post('/b/switch')->assertOk();

    $this->get('/b/invoices')->assertOk();
    $this->get('/a/invoices')->assertRedirect('/a/switch');
});

it('takes a confirmation from a switcher outside the tenant', function (): void {
    $this->actingAs($this->user)->post('/teams/b/switch')->assertOk();

    $this->get('/b/invoices')->assertOk();
});

it('takes a confirmation for another tenant from inside a tenant', function (): void {
    $this->actingAs($this->user)->post('/a/teams/b/switch')->assertOk();

    $this->get('/b/invoices')->assertOk();
    $this->get('/a/invoices')->assertRedirect('/a/switch');
});

it('asks a session that started with no landing preference', function (): void {
    $this->user->forgetCurrentTenant();

    $this->actingAs($this->user)->get('/a/invoices')->assertRedirect('/a/switch');
});

it('does not count the first tenant visited without a preference as confirmed', function (): void {
    $this->user->forgetCurrentTenant();

    $this->actingAs($this->user)->get('/b/dashboard')->assertOk();

    expect($this->user->fresh()?->currentTenantIs($this->b))->toBeTrue();

    $this->get('/b/invoices')->assertRedirect('/b/switch');
});

it('still refuses non-members after a confirmation', function (): void {
    $outsider = Tenant::query()->create(['slug' => 'c']);

    $this->actingAs($this->user)->post('/b/switch')->assertOk();

    $this->get('/c/invoices')->assertNotFound();
    $this->post('/c/switch')->assertNotFound();

    expect($outsider->exists)->toBeTrue();
});

it('keeps the intended URL for the confirmation screen', function (): void {
    $this->actingAs($this->user)->get('/b/invoices?page=2')
        ->assertRedirect('/b/switch')
        ->assertSessionHas('tenancy.intended', url('/b/invoices?page=2'));
});

it('returns to the form after confirming a switch from a submitted form', function (string $method, string $uri): void {
    // The form was opened in a, then another tab confirmed b.
    $this->actingAs($this->user)->get('/a/invoices/create')->assertOk();
    $this->post('/b/switch')->assertOk();

    $this->withHeader('referer', url('/a/invoices/create?draft=1'))->{$method}($uri)
        ->assertRedirect('/a/switch')
        ->assertSessionHas('tenancy.intended', url('/a/invoices/create?draft=1'));

    $this->post('/a/switch')->assertOk();
    $this->get(session('tenancy.intended'))->assertOk()->assertSee('invoice form');
})->with([
    'post' => ['post', '/a/invoices'],
    'put' => ['put', '/a/invoices/1'],
    'patch' => ['patch', '/a/invoices/1'],
    'delete' => ['delete', '/a/invoices/1'],
]);

it('returns to the last page visited when a submitted form sends no referer', function (): void {
    $this->actingAs($this->user)->get('/b/dashboard')->assertOk();

    $this->post('/b/invoices')
        ->assertRedirect('/b/switch')
        ->assertSessionHas('tenancy.intended', url('/b/dashboard'));
});

it('returns to the page that sent a JSON request', function (): void {
    $this->actingAs($this->user)->withHeader('referer', url('/b/dashboard'))->getJson('/b/invoices')
        ->assertRedirect('/b/switch')
        ->assertSessionHas('tenancy.intended', url('/b/dashboard'));
});
