<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Http\Middleware\IdentifyTenant;
use UbayedTanvir\LaravelTenancy\Http\Middleware\RequireTenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;

it('keeps the custom resolver and queue setting when scoped instances are flushed', function (): void {
    Tenant::query()->create(['slug' => 'custom']);

    Tenancy::resolveUsing(fn (Request $request): ?IsTenant => Tenant::query()
        ->where('slug', $request->header('X-Custom-Tenant'))
        ->first());
    Tenancy::shouldQueueBeTenantAware(value: false);

    // What queue workers and Octane do between jobs and requests.
    app()->forgetScopedInstances();
    Facade::clearResolvedInstances();

    expect(Tenancy::customResolver())->toBeInstanceOf(Closure::class)
        ->and(Tenancy::queueTenantAware())->toBeFalse();

    Route::middleware([IdentifyTenant::class, RequireTenant::class])
        ->get('/{tenant}/ping', fn (): string => (string) Tenancy::current()?->getRouteKey());

    // The path names no tenant the custom resolver accepts.
    $this->get('/custom/ping')->assertNotFound();
    $this->get('/custom/ping', ['X-Custom-Tenant' => 'custom'])->assertOk()->assertSee('custom');
});

it('binds no tenant for a keyless request with the documented API-key resolver', function (): void {
    Schema::table('tenants', function (Blueprint $blueprint): void {
        $blueprint->string('api_key_hash')->nullable();
    });

    Tenant::query()->create(['slug' => 'keyless']);
    $keyed = Tenant::query()->create(['slug' => 'keyed', 'api_key_hash' => hash('sha256', 'secret')]);

    // The example from the README and the Boost skill.
    Tenancy::resolveUsing(function (Request $request) {
        $token = $request->bearerToken();

        if (blank($token)) {
            return null;
        }

        return Tenant::query()->firstWhere('api_key_hash', hash('sha256', $token));
    });

    Route::middleware([IdentifyTenant::class, RequireTenant::class])
        ->get('/api/ping', fn (): string => (string) Tenancy::current()?->getRouteKey());

    $this->get('/api/ping')->assertNotFound();
    $this->get('/api/ping', ['Authorization' => 'Bearer '])->assertNotFound();
    $this->get('/api/ping', ['Authorization' => 'Basic c2VjcmV0'])->assertNotFound();
    $this->get('/api/ping', ['Authorization' => 'Bearer wrong'])->assertNotFound();
    $this->withToken('secret')->get('/api/ping')->assertOk()->assertSee($keyed->slug);
});
