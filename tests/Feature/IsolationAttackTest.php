<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use UbayedTanvir\LaravelTenancy\Database\TenantConstraint;
use UbayedTanvir\LaravelTenancy\Exceptions\CrossTenantWriteDenied;
use UbayedTanvir\LaravelTenancy\Exceptions\TenantContextMissing;
use UbayedTanvir\LaravelTenancy\Exceptions\TenantOwnershipImmutable;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Comment;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Post;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Role;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\RoleUser;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\StringTenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\User;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\TenantPivotSchema;

/*
 * Attempts to read or change tenant B's rows while tenant A is active.
 * Every test seeds one row per tenant and asserts B's row stays out of
 * reach.
 */

beforeEach(function (): void {
    TenantPivotSchema::create();

    $this->a = Tenant::query()->create(['slug' => 'a']);
    $this->b = Tenant::query()->create(['slug' => 'b']);

    $this->aPost = Tenancy::runFor($this->a, fn () => Post::query()->create(['title' => 'a-own']));
    $this->bPost = Tenancy::runFor($this->b, fn () => Post::query()->create(['title' => 'b-secret']));
});

/**
 * @return list<string>
 */
function tenantBTitles(): array
{
    return DB::table('posts')->where('tenant_id', Tenant::query()->where('slug', 'b')->value('id'))->orderBy('id')->pluck('title')->all();
}

describe('OR conditions in every shape', function (): void {
    it('cannot read tenant B through any OR form', function (Closure $attack): void {
        Tenancy::initialize($this->a);

        expect($attack(Post::query())->pluck('title')->all())->not->toContain('b-secret');
    })->with([
        'orWhereRaw first' => fn (Builder $query) => $query->orWhereRaw("title = 'b-secret'"),
        'lowercase raw or' => fn (Builder $query) => $query->whereRaw("title = 'b-secret' or 1 = 0"),
        'nested closure' => fn (Builder $query) => $query->where(fn (Builder $inner) => $inner->whereRaw("title = 'b-secret' OR 1 = 0")),
        'raw column expression' => fn (Builder $query) => $query->where(DB::raw("title = 'b-secret' OR 1"), '=', 1),
        'whereAny' => fn (Builder $query) => $query->whereAny(['title', 'title'], '=', 'b-secret'),
        'whereColumn or' => fn (Builder $query) => $query->whereColumn('title', 'title')->orWhereColumn('id', 'id'),
        'orWhere after a where' => fn (Builder $query) => $query->where('id', 0)->orWhere('title', 'b-secret'),
        'block comment' => fn (Builder $query) => $query->whereRaw("title = 'b-secret' OR 1 = 1 /* note */"),
    ]);

    it('cannot change tenant B through an OR in an update or delete', function (): void {
        Tenancy::initialize($this->a);

        Post::query()->whereRaw("title = 'b-secret' or 1 = 0")->update(['title' => 'pwned']);
        Post::query()->where('id', 0)->orWhere('title', 'b-secret')->delete();

        expect(tenantBTitles())->toBe(['b-secret']);
    });

    it('keeps forTenant() combined with an OR inside that tenant', function (): void {
        Tenancy::initialize($this->b);

        expect(Post::query()->forTenant($this->a)->where('id', 0)->orWhere('title', 'b-secret')->pluck('title')->all())->toBe([])
            ->and(Post::query()->forTenant($this->a)->where('id', 0)->orWhere('title', 'a-own')->pluck('title')->all())->toBe(['a-own']);
    });
});

describe('held and re-used queries', function (): void {
    it('does not read tenant A rows through a base query held into tenant B', function (): void {
        $held = Tenancy::runFor($this->a, fn () => Post::query()->toBase());

        expect(Tenancy::runFor($this->b, fn () => $held->pluck('title')->all()))->not->toContain('a-own');
    });

    it('groups an OR added to a scoped base query before a read', function (): void {
        Tenancy::initialize($this->a);

        expect(Post::query()->toBase()->orWhere('title', 'b-secret')->pluck('title')->all())->toBe(['a-own']);
    });

    it('groups an OR added by a scope registered on one query', function (): void {
        Tenancy::initialize($this->a);

        $titles = Post::query()
            ->withGlobalScope('or', fn (Builder $query) => $query->orWhere('title', 'b-secret'))
            ->pluck('title')
            ->all();

        expect($titles)->toBe(['a-own']);
    });

    it('leaves a deliberately unscoped query unscoped when it has a scoped subquery', function (): void {
        Tenancy::initialize($this->a);

        $titles = Post::query()->getQuery()
            ->whereNotExists(Comment::query()->whereColumn('comments.post_id', 'posts.id'))
            ->orderBy('id')
            ->pluck('title')
            ->all();

        expect($titles)->toBe(['a-own', 'b-secret']);
    });

    it('throws for a held scoped base query read with no tenant in strict mode', function (): void {
        $held = Tenancy::runFor($this->a, fn () => Post::query()->toBase());

        expect(fn () => $held->get())->toThrow(TenantContextMissing::class);
    });
});

describe('tenant column tampering', function (): void {
    it('ignores a mass-assigned tenant column', function (): void {
        Tenancy::initialize($this->a);

        $post = Post::query()->create(['title' => 'x', 'tenant_id' => $this->b->getKey()]);

        expect($post->tenant_id)->toBe($this->a->getKey());
    });

    it('rejects a forced tenant column on create', function (): void {
        Tenancy::initialize($this->a);

        expect(fn () => Post::query()->newModelInstance()->forceFill(['title' => 'x', 'tenant_id' => $this->b->getKey()])->save())
            ->toThrow(CrossTenantWriteDenied::class);
    });

    it('rejects moving a row to another tenant', function (): void {
        Tenancy::initialize($this->a);

        expect(fn () => $this->aPost->forceFill(['tenant_id' => $this->b->getKey()])->save())
            ->toThrow(TenantOwnershipImmutable::class);
    });

    it('ignores a tenant column passed to a pivot attach', function (): void {
        Tenancy::initialize($this->a);

        $user = User::query()->create(['name' => 'u']);
        $role = Role::query()->create(['name' => 'r']);

        $user->roles()->attach($role, ['tenant_id' => $this->b->getKey()]);

        expect(DB::table('role_user')->pluck('tenant_id')->all())->toBe([$this->a->getKey()]);
    });

    it('ignores a tenant column passed to updateExistingPivot', function (): void {
        $user = User::query()->create(['name' => 'u']);
        $role = Role::query()->create(['name' => 'r']);

        Tenancy::runFor($this->a, fn () => $user->roles()->attach($role, ['level' => 'a0']));
        Tenancy::runFor($this->a, fn () => $user->roles()->updateExistingPivot($role, ['tenant_id' => $this->b->getKey(), 'level' => 'x']));

        expect(DB::table('role_user')->pluck('tenant_id', 'level')->all())->toBe(['x' => $this->a->getKey()]);
    });
});

describe('relations and subqueries', function (): void {
    it('keeps whereDoesntHave and subquery selects inside the tenant', function (): void {
        Tenancy::runFor($this->b, fn () => Comment::query()->create(['post_id' => $this->aPost->getKey(), 'body' => 'b-comment']));

        Tenancy::initialize($this->a);

        $counted = Post::query()
            ->addSelect(['comments_total' => Comment::query()->selectRaw('count(*)')->whereColumn('post_id', 'posts.id')])
            ->sole();

        expect(Post::query()->whereDoesntHave('comments')->pluck('title')->all())->toBe(['a-own'])
            ->and($counted->comments_total)->toBe(0);
    });

    it('keeps the inverse pivot side and its existence queries inside the tenant', function (): void {
        $user = User::query()->create(['name' => 'u']);
        $role = Role::query()->create(['name' => 'r']);

        Tenancy::runFor($this->b, fn () => $user->roles()->attach($role));

        Tenancy::initialize($this->a);

        expect($role->users()->count())->toBe(0)
            ->and(Role::query()->whereHas('users')->count())->toBe(0)
            ->and(User::query()->whereHas('roles', fn (Builder $query) => $query->orWhereRaw('1 = 1'))->count())->toBe(0);
    });

    it('cannot reach another tenant through a raw OR on a pivot write', function (): void {
        $user = User::query()->create(['name' => 'u']);
        $role = Role::query()->create(['name' => 'r']);

        Tenancy::runFor($this->b, fn () => $user->roles()->attach($role, ['level' => 'b0']));
        Tenancy::runFor($this->a, fn () => $user->roles()->attach($role, ['level' => 'a0']));

        Tenancy::initialize($this->a);
        $user->roles()->wherePivot('level', 'b0')->orWherePivot('level', 'a0')->detach();

        expect(RoleUser::query()->acrossTenants()->pluck('level')->all())->toBe(['b0']);
    });
});

describe('tenant keys in generated SQL', function (): void {
    it('escapes a string tenant key in the pivot condition', function (): void {
        $tenant = new StringTenant;
        $tenant->setAttribute($tenant->getKeyName(), "x' OR '1'='1");
        Tenancy::initialize($tenant);

        $sql = new TenantConstraint('role_user.tenant_id', RoleUser::class)->getValue(DB::connection()->getQueryGrammar());

        expect($sql)->toBe(\sprintf('%s = %s', DB::getQueryGrammar()->wrap('role_user.tenant_id'), DB::connection()->getPdo()->quote("x' OR '1'='1")));
    });
});
