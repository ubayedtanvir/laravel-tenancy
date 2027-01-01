<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Http\Middleware\EnsureTenantMember;
use UbayedTanvir\LaravelTenancy\Http\Middleware\IdentifyTenant;
use UbayedTanvir\LaravelTenancy\Http\Middleware\RequireTenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Post;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\User;

beforeEach(function (): void {
    config(['app.debug' => false]);

    $this->a = Tenant::query()->create(['slug' => 'a']);
    $this->b = Tenant::query()->create(['slug' => 'b']);
    $this->postOfA = Tenancy::runFor($this->a, fn (): Post => Post::query()->create(['title' => 'a-post']));
    $this->postOfB = Tenancy::runFor($this->b, fn (): Post => Post::query()->create(['title' => 'b-post']));

    $this->user = User::query()->create(['name' => 'U']);
    $this->user->tenants()->attach($this->a);

    // 'web' substitutes bindings first, as it does in an application.
    Route::middleware(['web', 'tenant.identify', 'tenant.required', 'tenant.member'])
        ->get('/{tenant}/posts/{post}', fn (Tenant $tenant, Post $post): string => $post->title);
});

it('runs the tenant middleware before route-model binding', function (): void {
    resolve(Kernel::class);

    $priority = resolve(Router::class)->middlewarePriority;
    $position = fn (string $middleware): int|false => array_search($middleware, $priority, strict: true);

    expect($position(IdentifyTenant::class))->toBeLessThan($position(RequireTenant::class))
        ->and($position(RequireTenant::class))->toBeLessThan($position(EnsureTenantMember::class))
        ->and($position(EnsureTenantMember::class))->toBeLessThan($position(SubstituteBindings::class));
});

it('answers a non-member with the same 404 whether or not the tenant or record exists', function (): void {
    $this->actingAs($this->user);

    $responses = collect([
        '/missing/posts/'.$this->postOfB->getKey(),
        '/b/posts/'.$this->postOfB->getKey(),
        '/b/posts/'.$this->postOfA->getKey(),
        '/b/posts/999',
    ])->map(fn (string $uri): array => [
        $this->get($uri)->assertNotFound()->getContent(),
    ]);

    expect($responses->unique())->toHaveCount(1);
});

it('keeps a member on their own records only', function (): void {
    $this->actingAs($this->user);

    $this->get('/a/posts/'.$this->postOfA->getKey())->assertOk()->assertSee('a-post');
    $this->get('/a/posts/'.$this->postOfB->getKey())->assertNotFound();
});

it('renders a non-member 404 with no tenant bound', function (): void {
    $handler = resolve(ExceptionHandler::class);

    expect($handler)->toBeInstanceOf(Handler::class);

    /** @var Handler $handler */
    $handler->renderable(fn (NotFoundHttpException $notFoundHttpException): Response => response(
        'tenant='.(Tenancy::id() ?? 'none').';url='.(URL::getDefaultParameters()['tenant'] ?? 'none'),
        404,
    ));

    $this->actingAs($this->user);

    $unknown = $this->get('/missing/posts/1')->assertNotFound()->getContent();
    $forbidden = $this->get('/b/posts/'.$this->postOfB->getKey())->assertNotFound()->getContent();

    expect($forbidden)->toBe('tenant=none;url=none')
        ->and($unknown)->toBe($forbidden);
});
