<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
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

it('adds the tenant column however the guards are set', function (Closure $make, array $guarded): void {
    $model = $make();
    $model->fill(['tenant_id' => 9]);

    expect($model->getGuarded())->toBe($guarded)
        ->and($model->getAttributes())->toBe([]);
})->with([
    '#[Unguarded]' => [fn (): Model => new #[Unguarded] class extends Model
    {
        use BelongsToTenant;

        protected $table = 'posts';
    }, ['tenant_id']],
    '#[Guarded]' => [fn (): Model => new #[Guarded('title')] class extends Model
    {
        use BelongsToTenant;

        protected $table = 'posts';
    }, ['title', 'tenant_id']],
    '#[Guarded] with the tenant column' => [fn (): Model => new #[Guarded('tenant_id', 'title')] class extends Model
    {
        use BelongsToTenant;

        protected $table = 'posts';
    }, ['tenant_id', 'title']],
    '#[Guarded] on a pivot' => [fn (): Model => new #[Guarded('level')] class extends Pivot
    {
        use BelongsToTenant;

        protected $table = 'role_user';
    }, ['level', 'tenant_id']],
    '$guarded = false' => [fn (): Model => new class extends Model
    {
        use BelongsToTenant;

        protected $table = 'posts';

        protected $guarded = false;
    }, ['tenant_id']],
]);

it('adds the current tenant column however the guards are set', function (Closure $make, array $guarded): void {
    $model = $make();
    $model->fill(['current_tenant_id' => 9]);

    expect($model->getGuarded())->toBe($guarded)
        ->and($model->getAttributes())->toBe([]);
})->with([
    '#[Unguarded]' => [fn (): Model => new #[Unguarded] class extends Model
    {
        use TracksCurrentTenant;

        protected $table = 'users';
    }, ['current_tenant_id']],
    '#[Guarded]' => [fn (): Model => new #[Guarded('email')] class extends Model
    {
        use TracksCurrentTenant;

        protected $table = 'users';
    }, ['email', 'current_tenant_id']],
    '$guarded = false' => [fn (): Model => new class extends Model
    {
        use TracksCurrentTenant;

        protected $table = 'users';

        protected $guarded = false;
    }, ['current_tenant_id']],
]);

it('keeps a default-guarded model totally guarded when it is created unguarded', function (): void {
    Tenancy::initialize(Tenant::query()->create(['slug' => 'a']));

    $guardedPost = GuardedPost::query()->forceCreate(['title' => 'x']);

    expect($guardedPost->getGuarded())->toBe(['*'])
        ->and(fn (): bool => $guardedPost->update(['title' => 'y']))->toThrow(MassAssignmentException::class);

    $guardedUser = Model::unguarded(fn (): GuardedUser => new GuardedUser(['name' => 'x']));

    expect($guardedUser->getGuarded())->toBe(['*'])
        ->and($guardedUser->name)->toBe('x');
});
