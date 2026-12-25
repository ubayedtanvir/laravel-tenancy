<?php

declare(strict_types=1);

use PHPUnit\Framework\AssertionFailedError;
use UbayedTanvir\LaravelTenancy\Testing\InteractsWithTenancy;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Post;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;

uses(InteractsWithTenancy::class);

it('proves a scoped model is isolated between tenants', function (): void {
    $this->assertTenantIsolated(
        Post::class,
        Tenant::query()->create(['slug' => 'a']),
        Tenant::query()->create(['slug' => 'b']),
    );
});

it('checks that a row cannot move to another tenant', function (): void {
    $a = Tenant::query()->create(['slug' => 'a']);
    $b = Tenant::query()->create(['slug' => 'b']);
    $moves = [];

    Post::saving(function (Post $post) use (&$moves): void {
        if ($post->exists && $post->isDirty('tenant_id')) {
            $moves[] = [$post->getOriginal('tenant_id'), $post->tenant_id];
        }
    });

    $this->assertTenantIsolated(Post::class, $a, $b);

    expect($moves)->toBe([[$b->getKey(), $a->getKey()]]);
});

it('fails for a model whose rows can move to another tenant', function (): void {
    // Skips the update that would throw, as a model without the guard would.
    Post::saving(fn (Post $post): bool => ! $post->exists);

    $this->assertTenantIsolated(
        Post::class,
        Tenant::query()->create(['slug' => 'a']),
        Tenant::query()->create(['slug' => 'b']),
    );
})->throws(AssertionFailedError::class, 'Expected a TenantOwnershipImmutable');

it('binds a tenant with actingAsTenant', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'a']);

    $this->actingAsTenant($tenant);

    expect(tenant_id())->toBe($tenant->getKey());
});
