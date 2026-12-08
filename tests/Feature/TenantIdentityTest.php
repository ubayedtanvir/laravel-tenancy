<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Http\Middleware\EnsureTenantMember;
use UbayedTanvir\LaravelTenancy\TenancyManager;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\AccountUser;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;

function passMembershipGate(object $user): Response
{
    $request = Request::create('/x');
    $request->setUserResolver(fn (): object => $user);

    return new EnsureTenantMember(resolve(TenancyManager::class))
        ->handle($request, fn (): Response => new Response('ok'));
}

it('refuses a user of another tenant model whose key equals the tenant key', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'a']);
    $accountUser = AccountUser::query()->create(['name' => 'U']);

    expect($accountUser->getKey())->toBe($tenant->getKey());

    Tenancy::initialize($tenant);

    expect(Tenancy::is($accountUser))->toBeFalse()
        ->and(Tenancy::is($accountUser->getKey()))->toBeTrue()
        ->and(fn (): Response => passMembershipGate($accountUser))->toThrow(NotFoundHttpException::class);
});

it('admits a user of another tenant model through its membership', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'a']);
    $accountUser = AccountUser::query()->create(['name' => 'U']);
    $accountUser->tenants()->attach($tenant);

    Tenancy::initialize($tenant);

    expect(passMembershipGate($accountUser)->getContent())->toBe('ok');
});

it('still admits the tenant itself as the user', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'a']);

    Tenancy::initialize($tenant);

    expect(Tenancy::is(Tenant::query()->find($tenant->getKey())))->toBeTrue()
        ->and(passMembershipGate($tenant)->getContent())->toBe('ok');
});

it('heals a landing preference that points at a tenant sharing the user key', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'a']);
    $b = Tenant::query()->create(['slug' => 'b']);
    $accountUser = AccountUser::query()->create(['name' => 'U']);
    $accountUser->tenants()->attach($b);
    $accountUser->forceFill(['current_tenant_id' => $tenant->getKey()])->save();

    expect($accountUser->resolveLandingTenant()?->getKey())->toBe($b->getKey())
        ->and($accountUser->fresh()?->getAttribute('current_tenant_id'))->toBe($b->getKey());
});

it('gives no landing tenant to a user that only shares a tenant key', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'a']);
    $accountUser = AccountUser::query()->create(['name' => 'U']);
    $accountUser->forceFill(['current_tenant_id' => $tenant->getKey()])->save();

    expect($accountUser->resolveLandingTenant())->toBeNull()
        ->and($accountUser->fresh()?->getAttribute('current_tenant_id'))->toBeNull();
});

it('admits a member user that is a tenant of its own to its other tenants', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'a']);
    $b = Tenant::query()->create(['slug' => 'b']);
    $accountUser = AccountUser::query()->create(['name' => 'U']);
    $accountUser->tenants()->attach([$tenant->getKey(), $b->getKey()]);
    $accountUser->switchTo($b);

    expect($b->getKey())->not->toBe($accountUser->getKey())
        ->and($accountUser->resolveLandingTenant()?->getKey())->toBe($b->getKey())
        ->and($accountUser->fresh()?->getAttribute('current_tenant_id'))->toBe($b->getKey());
});
