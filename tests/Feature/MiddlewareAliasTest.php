<?php

declare(strict_types=1);

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use UbayedTanvir\LaravelTenancy\Exceptions\TenancyException;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Http\Middleware\EnsureTenantMember;
use UbayedTanvir\LaravelTenancy\Http\Middleware\IdentifyTenant;
use UbayedTanvir\LaravelTenancy\Http\Middleware\RequireTenant;
use UbayedTanvir\LaravelTenancy\TenancyServiceProvider;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Post;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\User;

beforeEach(function (): void {
    $this->a = Tenant::query()->create(['slug' => 'a']);
    $this->b = Tenant::query()->create(['slug' => 'b']);
    $this->post = Tenancy::runFor($this->b, fn (): Post => Post::query()->create(['title' => 'b-secret']));

    $this->user = User::query()->create(['name' => 'U']);
    $this->user->tenants()->attach($this->a);
});

/**
 * @param  list<string>  $middleware
 */
function routeBehind(array $middleware): void
{
    Route::middleware($middleware)->get('/{tenant}/posts/{post}', fn (Tenant $tenant, Post $post): string => $post->title);
}

it('identifies the tenant with tenant.identify', function (): void {
    routeBehind(['web', 'tenant.identify']);

    $this->get('/b/posts/'.$this->post->getKey())->assertOk()->assertSee('b-secret');
});

it('refuses the old [tenant] alias and names its replacement', function (array $middleware): void {
    routeBehind($middleware);

    $this->withoutExceptionHandling()->actingAs($this->user);

    expect(fn () => $this->get('/b/posts/'.$this->post->getKey()))
        ->toThrow(TenancyException::class, 'The [tenant] middleware alias was renamed to [tenant.identify].');
})->with([
    'before a bound model' => [['web', 'tenant']],
    'with the other aliases' => [['web', 'tenant', 'tenant.required', 'tenant.member']],
    'listed last' => [['web', 'tenant.member', 'tenant.required', 'tenant']],
]);

it('refuses the old alias inside a group with another name', function (): void {
    Route::middlewareGroup('team', ['tenant', 'tenant.required', 'tenant.member']);
    routeBehind(['web', 'team']);

    $this->withoutExceptionHandling()->actingAs($this->user);

    expect(fn () => $this->get('/b/posts/'.$this->post->getKey()))->toThrow(TenancyException::class);
});

it('answers with an error and no tenant data', function (): void {
    routeBehind(['web', 'tenant']);

    $this->actingAs($this->user)
        ->get('/b/posts/'.$this->post->getKey())
        ->assertInternalServerError()
        ->assertDontSee('b-secret');
});

it('uses a middleware group named [tenant] instead of the old alias', function (array $group): void {
    Route::middlewareGroup('tenant', $group);
    routeBehind(['web', 'tenant']);

    $own = Tenancy::runFor($this->a, fn (): Post => Post::query()->create(['title' => 'a-own']));

    $this->actingAs($this->user);

    $this->get('/a/posts/'.$own->getKey())->assertOk()->assertSee('a-own');
    $this->get('/b/posts/'.$this->post->getKey())->assertNotFound();
})->with([
    'of classes' => [[IdentifyTenant::class, RequireTenant::class, EnsureTenantMember::class]],
    'of aliases' => [['tenant.identify', 'tenant.required', 'tenant.member']],
]);

it("keeps an application's own [tenant] alias", function (): void {
    $router = resolve(Router::class);
    $router->aliasMiddleware('tenant', RequireTenant::class);

    app()->register(TenancyServiceProvider::class, force: true);

    expect($router->getMiddleware()['tenant'])->toBe(RequireTenant::class);
});

it('lists routes that still use the old alias', function (): void {
    routeBehind(['web', 'tenant']);

    expect(Artisan::call('route:list', ['-v' => true]))->toBe(0);
});
