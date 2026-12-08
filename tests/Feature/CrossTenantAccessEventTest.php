<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;
use UbayedTanvir\LaravelTenancy\Events\CrossTenantAccessGranted;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Post;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;

beforeEach(function (): void {
    $this->a = Tenant::query()->create(['slug' => 'a']);
    $this->b = Tenant::query()->create(['slug' => 'b']);

    Tenancy::runFor($this->a, fn () => Post::query()->create(['title' => 'a']));
    Tenancy::runFor($this->b, fn () => Post::query()->create(['title' => 'b']));

    Tenancy::initialize($this->a);

    Event::fake([CrossTenantAccessGranted::class]);
});

it('dispatches the event once when `acrossTenants()` reads', function (): void {
    expect(Post::query()->acrossTenants()->count())->toBe(2);

    Event::assertDispatchedTimes(CrossTenantAccessGranted::class, 1);
    Event::assertDispatched(fn (CrossTenantAccessGranted $event): bool => $event->tenant === $this->a
        && $event->model === Post::class
        && $event->target === null);
});

it('dispatches the event once when `acrossTenants()` updates', function (): void {
    expect(Post::query()->acrossTenants()->update(['title' => 'x']))->toBe(2);

    Event::assertDispatchedTimes(CrossTenantAccessGranted::class, 1);
});

it('dispatches the event once when `forTenant()` targets another tenant', function (): void {
    expect(Post::query()->forTenant($this->b)->pluck('title')->all())->toBe(['b']);

    Event::assertDispatchedTimes(CrossTenantAccessGranted::class, 1);
    Event::assertDispatched(fn (CrossTenantAccessGranted $event): bool => $event->tenant === $this->a
        && $event->model === Post::class
        && $event->target === $this->b->getKey());
});

it('dispatches the event when `forTenant()` is used with no current tenant', function (): void {
    Tenancy::end();

    expect(Post::query()->forTenant($this->b->getKey())->pluck('title')->all())->toBe(['b']);

    Event::assertDispatched(fn (CrossTenantAccessGranted $event): bool => ! $event->tenant instanceof IsTenant
        && $event->target === $this->b->getKey());
});

it('does not dispatch the event when `forTenant()` targets the current tenant', function (): void {
    expect(Post::query()->forTenant($this->a)->pluck('title')->all())->toBe(['a'])
        ->and(Post::query()->forTenant((string) $this->a->getKey())->count())->toBe(1);

    Event::assertNotDispatched(CrossTenantAccessGranted::class);
});

it('dispatches the event without a model from `crossTenant()`', function (): void {
    Tenancy::crossTenant(fn (): int => Post::query()->count());

    Event::assertDispatchedTimes(CrossTenantAccessGranted::class, 1);
    Event::assertDispatched(fn (CrossTenantAccessGranted $event): bool => $event->tenant === $this->a
        && $event->model === null
        && $event->target === null);
});
