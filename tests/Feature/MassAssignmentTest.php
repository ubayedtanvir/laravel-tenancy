<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;
use UbayedTanvir\LaravelTenancy\Concerns\TracksCurrentTenant;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\GuardedPost;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\GuardedUser;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;

it('keeps a default-guarded tenant model totally guarded', function (): void {
    $guardedPost = new GuardedPost;

    expect($guardedPost->totallyGuarded())->toBeTrue()
        ->and($guardedPost->getGuarded())->toBe(['*'])
        ->and(fn (): GuardedPost => new GuardedPost(['title' => 'x']))->toThrow(MassAssignmentException::class);
});

it('keeps a default-guarded user totally guarded', function (): void {
    $guardedUser = new GuardedUser;

    expect($guardedUser->totallyGuarded())->toBeTrue()
        ->and($guardedUser->getGuarded())->toBe(['*'])
        ->and(fn (): GuardedUser => new GuardedUser(['name' => 'x']))->toThrow(MassAssignmentException::class);
});

it('still stamps the tenant on a default-guarded model', function (): void {
    $tenant = Tenant::query()->create(['slug' => 'a']);

    Tenancy::initialize($tenant);

    $guardedPost = new GuardedPost;
    $guardedPost->title = 'x';
    $guardedPost->save();

    expect($guardedPost->tenant_id)->toBe($tenant->getKey());
});

it('adds the tenant column to an explicit guarded list', function (): void {
    $model = new class extends Model
    {
        use BelongsToTenant;

        protected $table = 'posts';

        protected $guarded = ['title'];
    };

    $model->fill(['tenant_id' => 9, 'title' => 'x']);

    expect($model->getGuarded())->toBe(['title', 'tenant_id'])
        ->and($model->getAttributes())->toBe([]);
});

it('adds the current tenant column to an explicit guarded list', function (): void {
    $model = new class extends Model
    {
        use TracksCurrentTenant;

        protected $table = 'users';

        protected $guarded = ['email'];
    };

    $model->fill(['current_tenant_id' => 9, 'name' => 'x']);

    expect($model->getGuarded())->toBe(['email', 'current_tenant_id'])
        ->and($model->getAttributes())->toBe(['name' => 'x']);
});
