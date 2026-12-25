<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;
use UbayedTanvir\LaravelTenancy\Database\Relations\TenantBelongsToMany;
use UbayedTanvir\LaravelTenancy\Database\TenantPivot;
use UbayedTanvir\LaravelTenancy\Exceptions\TenantContextMissing;
use UbayedTanvir\LaravelTenancy\Exceptions\UnsupportedTenantQuery;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\CustomBelongsToMany;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Post;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Role;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\RoleUser;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tag;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Taggable;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\User;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\TenantPivotSchema;

beforeEach(function (): void {
    TenantPivotSchema::create();

    $this->a = Tenant::query()->create(['slug' => 'a']);
    $this->b = Tenant::query()->create(['slug' => 'b']);

    $this->user = User::query()->create(['name' => 'u1']);
    $this->other = User::query()->create(['name' => 'u2']);

    $this->admin = Role::query()->create(['name' => 'admin']);
    $this->viewer = Role::query()->create(['name' => 'viewer']);
    $this->auditor = Role::query()->create(['name' => 'auditor']);

    $this->tag = Tag::query()->create(['name' => 'vip']);
});

/**
 * Pivot rows as stored, keyed by tenant: [slug => level].
 *
 * @return array<string, string|null>
 */
function roleLevels(User $user, Role $role): array
{
    return DB::table('role_user')
        ->where('user_id', $user->getKey())
        ->where('role_id', $role->getKey())
        ->join('tenants', 'tenants.id', '=', 'tenant_id')
        ->orderBy('slug')
        ->pluck('level', 'slug')
        ->all();
}

/**
 * @return array<string, string|null>
 */
function tagLevels(User $user, Tag $tag): array
{
    return DB::table('taggables')
        ->where('taggable_id', $user->getKey())
        ->where('tag_id', $tag->getKey())
        ->join('tenants', 'tenants.id', '=', 'tenant_id')
        ->orderBy('slug')
        ->pluck('level', 'slug')
        ->all();
}

/**
 * The same user-role pair in both tenants, inserted B first so a lookup by
 * the pair alone finds B's row.
 */
function sharedRoleInBothTenants(object $test): void
{
    Tenancy::runFor($test->b, fn () => $test->user->roles()->attach($test->admin, ['level' => 'b0']));
    Tenancy::runFor($test->a, fn () => $test->user->roles()->attach($test->admin, ['level' => 'a0']));
}

describe('reads', function (): void {
    it('scopes lazy and eager relation reads to the current tenant', function (): void {
        Tenancy::runFor($this->b, fn () => $this->user->roles()->attach($this->admin));
        Tenancy::runFor($this->a, fn () => $this->user->roles()->attach($this->viewer));

        Tenancy::initialize($this->a);

        expect($this->user->roles()->pluck('name')->all())->toBe(['viewer'])
            ->and(User::query()->with('roles')->find($this->user->getKey())?->roles->pluck('name')->all())->toBe(['viewer']);
    });

    it('scopes `whereHas()` and `withCount()` to the current tenant', function (): void {
        Tenancy::runFor($this->b, fn () => $this->other->roles()->attach($this->admin));
        Tenancy::runFor($this->a, fn () => $this->user->roles()->attach($this->viewer));

        Tenancy::initialize($this->a);

        expect(User::query()->whereHas('roles')->pluck('name')->all())->toBe(['u1'])
            ->and(User::query()->withCount('roles')->orderBy('id')->pluck('roles_count')->all())->toBe([1, 0]);
    });

    it('hydrates the tenant column on every pivot', function (): void {
        sharedRoleInBothTenants($this);

        Tenancy::initialize($this->a);

        $pivot = $this->user->roles()->sole()->pivot;

        expect($pivot)->toBeInstanceOf(RoleUser::class)
            ->and((int) $pivot->tenant_id)->toBe($this->a->getKey());
    });

    it('uses a tenant pivot model when the relation names none', function (): void {
        Tenancy::runFor($this->b, fn () => $this->user->plainRoles()->attach($this->admin));
        Tenancy::runFor($this->a, fn () => $this->user->plainRoles()->attach($this->viewer));

        Tenancy::initialize($this->a);

        expect($this->user->plainRoles()->pluck('name')->all())->toBe(['viewer'])
            ->and($this->user->plainRoles()->sole()->pivot)->toBeInstanceOf(TenantPivot::class);
    });

    it('scopes polymorphic relations to the current tenant', function (): void {
        Tenancy::runFor($this->b, fn () => $this->user->tags()->attach($this->tag, ['level' => 'b0']));

        Tenancy::initialize($this->a);

        expect($this->user->tags()->count())->toBe(0);

        $this->user->tags()->attach($this->tag, ['level' => 'a0']);

        expect($this->user->tags()->sole()->pivot)->toBeInstanceOf(Taggable::class)
            ->and(tagLevels($this->user, $this->tag))->toBe(['a' => 'a0', 'b' => 'b0']);
    });

    it('throws with no tenant in strict mode and crosses tenants only explicitly', function (): void {
        sharedRoleInBothTenants($this);

        expect(fn () => $this->user->roles()->get())->toThrow(TenantContextMissing::class)
            ->and(Tenancy::crossTenant(fn () => $this->user->roles()->count()))->toBe(2);
    });
});

describe('writes', function (): void {
    it('stamps attached rows with the current tenant', function (): void {
        Tenancy::runFor($this->a, fn () => $this->user->roles()->attach($this->admin, ['level' => 'a0']));

        expect(roleLevels($this->user, $this->admin))->toBe(['a' => 'a0']);
    });

    it('computes `sync()`, `toggle()` and `detach()` from the current tenant only', function (): void {
        Tenancy::runFor($this->b, fn () => $this->user->roles()->attach([$this->admin->getKey(), $this->viewer->getKey()]));

        Tenancy::initialize($this->a);

        expect($this->user->roles()->toggle([$this->admin->getKey()]))->toBe(['attached' => [$this->admin->getKey()], 'detached' => []]);

        $this->user->roles()->sync([$this->viewer->getKey()]);
        $this->user->roles()->detach();

        expect(roleLevels($this->user, $this->admin))->toBe(['b' => null])
            ->and(roleLevels($this->user, $this->viewer))->toBe(['b' => null]);
    });

    it("changes only the current tenant's row through `updateExistingPivot()`", function (): void {
        sharedRoleInBothTenants($this);

        Tenancy::runFor($this->a, fn () => $this->user->roles()->updateExistingPivot($this->admin, ['level' => 'x']));

        expect(roleLevels($this->user, $this->admin))->toBe(['a' => 'x', 'b' => 'b0']);
    });

    it("saves a pivot only to its own tenant's row", function (): void {
        sharedRoleInBothTenants($this);

        $pivot = Tenancy::runFor($this->a, fn () => $this->user->roles()->sole()->pivot);
        $pivot->level = 'x';

        Tenancy::runFor($this->b, fn () => $pivot->save());

        expect(roleLevels($this->user, $this->admin))->toBe(['a' => 'x', 'b' => 'b0']);
    });

    it('saves a pivot read inside `crossTenant()` only to its own row', function (): void {
        sharedRoleInBothTenants($this);

        Tenancy::crossTenant(function (): void {
            $pivot = $this->user->roles()->wherePivot('tenant_id', $this->a->getKey())->sole()->pivot;

            $pivot->level = 'x';
            $pivot->save();
        });

        expect(roleLevels($this->user, $this->admin))->toBe(['a' => 'x', 'b' => 'b0']);
    });

    it('refuses a composite pivot write with an unknown tenant inside `crossTenant()`', function (): void {
        sharedRoleInBothTenants($this);

        $pivot = RoleUser::fromRawAttributes($this->user, [
            'user_id' => $this->user->getKey(),
            'role_id' => $this->admin->getKey(),
            'level' => 'a0',
        ], 'role_user', exists: true)->setPivotKeys('user_id', 'role_id');

        $pivot->level = 'x';

        expect(fn () => Tenancy::crossTenant(fn () => $pivot->save()))->toThrow(UnsupportedTenantQuery::class)
            ->and(fn () => Tenancy::crossTenant(fn () => $pivot->delete()))->toThrow(UnsupportedTenantQuery::class)
            ->and(roleLevels($this->user, $this->admin))->toBe(['a' => 'a0', 'b' => 'b0']);
    });

    it('binds a pivot with an unknown tenant to the current tenant outside `crossTenant()`', function (): void {
        sharedRoleInBothTenants($this);

        $pivot = RoleUser::fromRawAttributes($this->user, [
            'user_id' => $this->user->getKey(),
            'role_id' => $this->admin->getKey(),
            'level' => 'b0',
        ], 'role_user', exists: true)->setPivotKeys('user_id', 'role_id');

        $pivot->level = 'x';

        Tenancy::runFor($this->a, fn () => $pivot->save());

        expect(roleLevels($this->user, $this->admin))->toBe(['a' => 'x', 'b' => 'b0']);
    });

    it("changes only the current tenant's polymorphic pivot", function (): void {
        Tenancy::runFor($this->b, fn () => $this->user->tags()->attach($this->tag, ['level' => 'b0']));
        Tenancy::runFor($this->a, fn () => $this->user->tags()->attach($this->tag, ['level' => 'a0']));

        Tenancy::runFor($this->a, fn () => $this->user->tags()->updateExistingPivot($this->tag, ['level' => 'x']));
        Tenancy::runFor($this->a, fn () => $this->user->tags()->detach($this->tag));

        expect(tagLevels($this->user, $this->tag))->toBe(['b' => 'b0']);
    });
});

describe('reloading', function (): void {
    it("reloads a pivot from its own tenant's row", function (): void {
        sharedRoleInBothTenants($this);

        Tenancy::initialize($this->a);

        $pivot = $this->user->roles()->sole()->pivot;

        expect($pivot->fresh()?->level)->toBe('a0')
            ->and((int) $pivot->fresh()?->tenant_id)->toBe($this->a->getKey());
    });

    it('saves only the own row after `refresh()`', function (): void {
        sharedRoleInBothTenants($this);

        Tenancy::initialize($this->a);

        $pivot = $this->user->roles()->sole()->pivot;
        $pivot->refresh();
        $pivot->level = 'x';
        $pivot->save();

        expect(roleLevels($this->user, $this->admin))->toBe(['a' => 'x', 'b' => 'b0']);
    });

    it("reloads a polymorphic pivot from its own tenant's row", function (): void {
        Tenancy::runFor($this->b, fn () => $this->user->tags()->attach($this->tag, ['level' => 'b0']));
        Tenancy::runFor($this->a, fn () => $this->user->tags()->attach($this->tag, ['level' => 'a0']));

        Tenancy::initialize($this->a);

        expect($this->user->tags()->sole()->pivot->fresh()?->level)->toBe('a0');
    });

    it('leaves `fresh()` and `refresh()` on id-keyed models unchanged', function (): void {
        Tenancy::initialize($this->a);

        $post = Post::query()->create(['title' => 'one']);
        DB::table('posts')->where('id', $post->getKey())->update(['title' => 'two']);

        expect($post->fresh()?->title)->toBe('two')
            ->and($post->refresh()->title)->toBe('two');
    });
});

describe('deleting', function (): void {
    it("deletes only the pivot's own row inside `crossTenant()`", function (): void {
        sharedRoleInBothTenants($this);

        Tenancy::crossTenant(function (): void {
            $this->user->roles()->wherePivot('tenant_id', $this->a->getKey())->sole()->pivot->delete();
        });

        expect(roleLevels($this->user, $this->admin))->toBe(['b' => 'b0']);
    });

    it("detaches only the filtered tenant's row inside `crossTenant()`", function (): void {
        sharedRoleInBothTenants($this);

        Tenancy::crossTenant(fn () => $this->user->roles()->wherePivot('tenant_id', $this->a->getKey())->detach($this->admin));

        expect(roleLevels($this->user, $this->admin))->toBe(['b' => 'b0']);
    });

    it("deletes only the pivot's own row under another tenant", function (): void {
        sharedRoleInBothTenants($this);

        $pivot = Tenancy::runFor($this->a, fn () => $this->user->roles()->sole()->pivot);

        Tenancy::runFor($this->b, fn () => $pivot->delete());

        expect(roleLevels($this->user, $this->admin))->toBe(['b' => 'b0']);
    });

    it("deletes only a polymorphic pivot's own row", function (): void {
        Tenancy::runFor($this->b, fn () => $this->user->tags()->attach($this->tag, ['level' => 'b0']));
        Tenancy::runFor($this->a, fn () => $this->user->tags()->attach($this->tag, ['level' => 'a0']));

        $pivot = Tenancy::runFor($this->a, fn () => $this->user->tags()->sole()->pivot);

        Tenancy::crossTenant(fn () => $pivot->delete());

        expect(tagLevels($this->user, $this->tag))->toBe(['b' => 'b0']);
    });
});

describe('held relations', function (): void {
    it('follows the tenant that is current when the relation runs', function (): void {
        Tenancy::runFor($this->a, fn () => $this->user->roles()->attach($this->viewer));
        Tenancy::runFor($this->b, fn () => $this->user->roles()->attach($this->admin));

        $relation = Tenancy::runFor($this->a, fn () => $this->user->roles());

        expect(Tenancy::runFor($this->b, fn () => $relation->pluck('name')->all()))->toBe(['admin'])
            ->and(fn () => $relation->get())->toThrow(TenantContextMissing::class);
    });

    it('follows the current tenant for a `whereHas()` built in another tenant', function (): void {
        Tenancy::runFor($this->b, fn () => $this->other->roles()->attach($this->admin));
        Tenancy::runFor($this->a, fn () => $this->user->roles()->attach($this->viewer));

        $query = Tenancy::runFor($this->b, fn () => User::query()->whereHas('roles'));

        expect(Tenancy::runFor($this->a, fn () => $query->pluck('name')->all()))->toBe(['u1']);
    });

    it('does not keep `crossTenant()` on a relation built inside it', function (): void {
        sharedRoleInBothTenants($this);

        $relation = Tenancy::crossTenant(fn () => $this->user->roles());

        expect(Tenancy::runFor($this->a, fn () => $relation->count()))->toBe(1);
    });

    it('writes a stale relation into the current tenant', function (): void {
        $relation = Tenancy::runFor($this->a, fn () => $this->user->roles());

        Tenancy::runFor($this->b, fn () => $relation->attach($this->admin, ['level' => 'b0']));
        Tenancy::runFor($this->b, fn () => $relation->updateExistingPivot($this->admin, ['level' => 'x']));

        expect(roleLevels($this->user, $this->admin))->toBe(['b' => 'x']);
    });
});

describe('OR conditions', function (): void {
    it('keeps an `orWhere()` on the relation inside the tenant', function (): void {
        Tenancy::runFor($this->b, fn () => $this->other->roles()->attach($this->auditor));
        Tenancy::runFor($this->a, fn () => $this->user->roles()->attach($this->viewer));

        Tenancy::initialize($this->a);

        $lazy = $this->user->roles()->where('name', 'nope')->orWhere('roles.name', 'auditor')->pluck('name')->all();
        $eager = User::query()
            ->with(['roles' => fn ($query) => $query->where('name', 'nope')->orWhere('roles.name', 'auditor')])
            ->find($this->user->getKey())
            ?->roles->pluck('name')->all();

        expect($lazy)->toBe([])
            ->and($eager)->toBe([]);
    });

    it('keeps a raw OR on the relation inside the tenant', function (): void {
        Tenancy::runFor($this->b, fn () => $this->user->roles()->attach($this->auditor));
        Tenancy::runFor($this->a, fn () => $this->user->roles()->attach($this->viewer));

        Tenancy::initialize($this->a);

        expect($this->user->roles()->whereRaw("roles.name = 'auditor' OR roles.name = 'nope'")->pluck('name')->all())->toBe([]);
    });

    it('keeps `orWherePivot()` writes inside the tenant whatever the insertion order', function (): void {
        sharedRoleInBothTenants($this);

        Tenancy::initialize($this->a);

        $this->user->roles()->wherePivot('level', 'b0')->orWherePivot('level', 'nope')->updateExistingPivot($this->admin, ['level' => 'x']);
        $this->user->roles()->wherePivot('level', 'b0')->orWherePivot('level', 'nope')->detach($this->admin);

        expect(roleLevels($this->user, $this->admin))->toBe(['a' => 'a0', 'b' => 'b0']);
    });

    it('keeps OR closures in `whereHas()` and `withCount()` correct', function (): void {
        Tenancy::runFor($this->b, fn () => $this->other->roles()->attach($this->auditor));
        Tenancy::runFor($this->a, fn () => $this->user->roles()->attach($this->viewer));

        Tenancy::initialize($this->a);

        $constraint = fn ($query) => $query->where('name', 'viewer')->orWhere('roles.name', 'auditor');

        expect(User::query()->whereHas('roles', $constraint)->pluck('name')->all())->toBe(['u1'])
            ->and(User::query()->withCount(['roles' => $constraint])->orderBy('id')->pluck('roles_count')->all())->toBe([1, 0]);
    });
});

describe('configuration', function (): void {
    it('names the relation after the calling method, as Laravel does', function (): void {
        expect($this->user->roles()->getRelationName())->toBe('roles')
            ->and($this->user->tags()->getRelationName())->toBe('tags');
    });

    it('supports the inverse polymorphic side', function (): void {
        Tenancy::runFor($this->b, fn () => $this->user->tags()->attach($this->tag));
        Tenancy::runFor($this->a, fn () => $this->other->tags()->attach($this->tag));

        Tenancy::initialize($this->a);

        expect($this->tag->users()->pluck('name')->all())->toBe(['u2']);
    });

    it('refuses a custom relation class it cannot copy safely', function (): void {
        $relation = new CustomBelongsToMany(Role::query(), $this->user, 'role_user', 'user_id', 'role_id', 'id', 'id');

        expect(fn (): TenantBelongsToMany => TenantBelongsToMany::fromRelation($relation))
            ->toThrow(UnsupportedTenantQuery::class);
    });

    it('refuses a pivot model without `BelongsToTenant`', function (): void {
        expect(fn () => $this->user->belongsToManyInTenant(Role::class)->using(Pivot::class))
            ->toThrow(UnsupportedTenantQuery::class)
            ->and(fn () => $this->user->roles()->using(Pivot::class))
            ->toThrow(UnsupportedTenantQuery::class);
    });

    it('accepts a pivot model set after the relation is built', function (): void {
        Tenancy::runFor($this->a, fn () => $this->user->plainRoles()->using(RoleUser::class)->attach($this->admin, ['level' => 'a0']));

        expect(DB::table('member_roles')->pluck('tenant_id')->all())->toBe([1])
            ->and(Tenancy::runFor($this->b, fn () => $this->user->plainRoles()->using(RoleUser::class)->count()))->toBe(0);
    });
});
