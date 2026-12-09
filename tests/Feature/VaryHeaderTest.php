<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpCache\HttpCache;
use Symfony\Component\HttpKernel\HttpCache\Store;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Http\Middleware\IdentifyTenant;
use UbayedTanvir\LaravelTenancy\Http\Middleware\RequireTenant;
use UbayedTanvir\LaravelTenancy\Resolvers\HeaderTenantResolver;
use UbayedTanvir\LaravelTenancy\Resolvers\PathTenantResolver;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Support\HttpCacheKernel;

beforeEach(function (): void {
    Tenant::query()->create(['slug' => 'a']);
    Tenant::query()->create(['slug' => 'b']);
});

function useResolver(string|array $resolver): void
{
    config(['tenancy.resolver' => $resolver]);
    app()->forgetScopedInstances();
}

it('varies a header-resolved response on the tenant header', function (): void {
    useResolver(HeaderTenantResolver::class);

    Route::middleware([IdentifyTenant::class, RequireTenant::class])
        ->get('/ping', fn (): string => (string) Tenancy::current()?->getRouteKey());

    $this->get('/ping', ['X-Tenant' => 'a'])
        ->assertOk()
        ->assertSee('a')
        ->assertHeader('Vary', 'X-Tenant');
});

it('varies a response the tenant header failed to resolve', function (): void {
    useResolver(HeaderTenantResolver::class);

    Route::middleware([IdentifyTenant::class])->get('/ping', fn (): string => 'none');

    $this->get('/ping')->assertOk()->assertHeader('Vary', 'X-Tenant');
});

it('varies on the configured tenant header', function (): void {
    config(['tenancy.header' => 'X-Team']);
    useResolver(HeaderTenantResolver::class);

    Route::middleware([IdentifyTenant::class])->get('/ping', fn (): string => 'ok');

    $this->get('/ping', ['X-Team' => 'a'])->assertHeader('Vary', 'X-Team');
});

it('merges the tenant header into a Vary the app set, as one header line', function (): void {
    useResolver(HeaderTenantResolver::class);

    Route::middleware([IdentifyTenant::class])
        ->get('/ping', fn (): Response => response('ok')->header('Vary', 'Accept-Encoding, Accept'));

    $response = $this->get('/ping', ['X-Tenant' => 'a']);

    expect($response->headers->all('vary'))->toBe(['Accept-Encoding, Accept, X-Tenant']);
});

it('does not repeat a tenant header the app already varies on', function (): void {
    useResolver(HeaderTenantResolver::class);

    Route::middleware([IdentifyTenant::class])
        ->get('/ping', fn (): Response => response('ok')->header('Vary', 'x-tenant'));

    expect($this->get('/ping', ['X-Tenant' => 'a'])->headers->all('vary'))->toBe(['x-tenant']);
});

it('keeps the tenant header when precognition rewrites Vary', function (): void {
    useResolver(HeaderTenantResolver::class);

    Route::middleware([IdentifyTenant::class, HandlePrecognitiveRequests::class])
        ->get('/ping', fn (): Response => response('ok')->header('Vary', 'Accept'));

    $vary = $this->get('/ping', ['X-Tenant' => 'a'])->headers->all('vary');

    expect($vary)->toHaveCount(1)
        ->and(array_map(trim(...), explode(',', $vary[0])))->toEqualCanonicalizing(['Accept', 'X-Tenant', 'Precognition']);
});

it('varies when a resolver chain reads the tenant header', function (): void {
    useResolver([PathTenantResolver::class, HeaderTenantResolver::class]);

    Route::middleware([IdentifyTenant::class])->get('/ping', fn (): string => 'ok');
    Route::middleware([IdentifyTenant::class])->get('/{tenant}/ping', fn (): string => 'ok');

    $this->get('/ping', ['X-Tenant' => 'a'])->assertHeader('Vary', 'X-Tenant');
    $this->get('/a/ping')->assertHeader('Vary', 'X-Tenant');
});

it('adds no Vary to a path-resolved response', function (): void {
    Route::middleware([IdentifyTenant::class, RequireTenant::class])->get('/{tenant}/ping', fn (): string => 'ok');

    $this->get('/a/ping')->assertOk()->assertHeaderMissing('Vary');
});

it('adds no Vary for a custom resolver', function (): void {
    useResolver(HeaderTenantResolver::class);
    Tenancy::resolveUsing(fn (): Tenant => Tenant::query()->where('slug', 'a')->firstOrFail());

    Route::middleware([IdentifyTenant::class])->get('/ping', fn (): string => 'ok');

    $this->get('/ping', ['X-Tenant' => 'a'])->assertOk()->assertHeaderMissing('Vary');
});

it('keeps a shared cache from serving one tenant to another', function (): void {
    useResolver(HeaderTenantResolver::class);

    Route::middleware([IdentifyTenant::class, RequireTenant::class])
        ->get('/ping', fn (): Response => response((string) Tenancy::current()?->getRouteKey())
            ->setPublic()
            ->setMaxAge(60));

    $directory = sys_get_temp_dir().'/tenancy-http-cache-'.bin2hex(random_bytes(6));
    $httpCache = new HttpCache(new HttpCacheKernel(resolve(Kernel::class)), new Store($directory), options: ['debug' => true]);

    $request = function (string $tenant) use ($httpCache): Response {
        $symfonyRequest = SymfonyRequest::create('http://localhost/ping');
        $symfonyRequest->headers->set('X-Tenant', $tenant);

        return $httpCache->handle($symfonyRequest);
    };

    try {
        $a = $request('a');
        $b = $request('b');
        $againA = $request('a');
    } finally {
        File::deleteDirectory($directory);
    }

    expect($a->getContent())->toBe('a')
        ->and($b->getContent())->toBe('b')
        ->and($b->headers->get('X-Symfony-Cache'))->toContain('miss')
        ->and($againA->getContent())->toBe('a')
        ->and($againA->headers->get('X-Symfony-Cache'))->toContain('fresh');
});
