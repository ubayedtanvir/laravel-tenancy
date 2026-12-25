<?php

declare(strict_types=1);

use Illuminate\Contracts\Database\Query\ConditionExpression;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Support\Facades\DB;
use UbayedTanvir\LaravelTenancy\Exceptions\TenantContextMissing;
use UbayedTanvir\LaravelTenancy\Exceptions\UnsupportedTenantQuery;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\CustomBuilderPost;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Note;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Post;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\RawScopedPost;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\ReplacedBaseBuilderPost;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\TenantPivotSchema;

beforeEach(function (): void {
    TenantPivotSchema::create();

    $this->a = Tenant::query()->create(['slug' => 'a']);
    $this->b = Tenant::query()->create(['slug' => 'b']);

    Tenancy::runFor($this->a, function (): void {
        Post::query()->create(['title' => 'a-own']);
        Note::query()->create(['body' => 'a-own']);
    });

    Tenancy::runFor($this->b, function (): void {
        Post::query()->create(['title' => 'b-dummy']);
        Note::query()->create(['body' => 'b-dummy']);
    });
});

/**
 * @return list<string>
 */
function titlesOf(Tenant $tenant): array
{
    return DB::table('posts')->where('tenant_id', $tenant->getKey())->orderBy('id')->pluck('title')->all();
}

/**
 * @return list<string>
 */
function noteBodiesOf(Tenant $tenant): array
{
    return DB::table('notes')->where('tenant_id', $tenant->getKey())->orderBy('id')->pluck('body')->all();
}

describe('raw OR conditions', function (): void {
    it('keeps a raw OR read inside the tenant', function (): void {
        Tenancy::initialize($this->a);

        expect(Post::query()->whereRaw("title = 'b-dummy' OR title = 'nope'")->pluck('title')->all())->toBe([])
            ->and(Post::query()->whereRaw("title = 'a-own' OR title = 'b-dummy'")->pluck('title')->all())->toBe(['a-own']);
    });

    it('keeps raw OR updates and deletes inside the tenant', function (): void {
        Tenancy::initialize($this->a);

        expect(Post::query()->whereRaw("title = 'b-dummy' OR title = 'nope'")->update(['title' => 'x']))->toBe(0)
            ->and(Post::query()->whereRaw("title = 'b-dummy' OR title = 'nope'")->delete())->toBe(0)
            ->and(titlesOf($this->b))->toBe(['b-dummy']);
    });

    it("keeps a raw OR from the model's own global scope inside the tenant", function (): void {
        Tenancy::initialize($this->a);

        expect(RawScopedPost::query()->pluck('title')->all())->toBe([])
            ->and(RawScopedPost::query()->update(['title' => 'x']))->toBe(0)
            ->and(titlesOf($this->b))->toBe(['b-dummy']);
    });

    it('keeps writes inside the tenant when a scope is added to one query', function (): void {
        Tenancy::initialize($this->a);

        $query = Post::query()->withGlobalScope('raw-or', fn ($query) => $query->whereRaw("title = 'nope' OR title = 'b-dummy'"));

        expect($query->update(['title' => 'x']))->toBe(0)
            ->and(titlesOf($this->b))->toBe(['b-dummy']);
    });

    it('keeps `forTenant()` combined with a raw OR inside that tenant', function (): void {
        Tenancy::initialize($this->b);

        expect(Post::query()->forTenant($this->a)->whereRaw("title = 'a-own' OR title = 'b-dummy'")->pluck('title')->all())
            ->toBe(['a-own']);
    });

    it('groups a condition expression containing OR', function (): void {
        Tenancy::initialize($this->a);

        $condition = new class implements ConditionExpression
        {
            public function getValue(Grammar $grammar): string
            {
                return "title = 'b-dummy' OR title = 'nope'";
            }
        };

        expect(Post::query()->where($condition)->pluck('title')->all())->toBe([]);
    });

    it('groups a raw expression used as a where value', function (): void {
        Tenancy::initialize($this->a);

        expect(Post::query()->where('title', DB::raw("'b-dummy' OR title = 'nope'"))->pluck('title')->all())->toBe([]);
    });

    it('does not let a trailing line comment remove the tenant predicate', function (): void {
        Tenancy::initialize($this->a);

        expect(Post::query()->whereRaw("title = 'b-dummy' OR title = 'a-own' -- search")->pluck('title')->all())
            ->toBe(['a-own']);
    });

    it('leaves raw conditions without OR unchanged', function (): void {
        Tenancy::initialize($this->a);

        expect(Post::query()->whereRaw("title = 'a-own'")->pluck('title')->all())->toBe(['a-own'])
            ->and(Post::query()->whereRaw("title like 'a-%'")->count())->toBe(1);
    });

    it('still crosses tenants through the explicit escape hatches', function (): void {
        Tenancy::initialize($this->a);

        expect(Post::query()->acrossTenants()->whereRaw("title = 'b-dummy' OR title = 'nope'")->count())->toBe(1)
            ->and(Post::query()->acrossTenants()->count())->toBe(2)
            ->and(Tenancy::crossTenant(fn () => Post::query()->count()))->toBe(2);
    });
});

describe('writes that skip global scopes', function (): void {
    it('keeps `where()->orWhere()->forceDelete()` inside the tenant', function (): void {
        Tenancy::initialize($this->a);

        expect(Note::query()->where('body', 'b-dummy')->orWhere('body', 'nope')->forceDelete())->toBe(0)
            ->and(Post::query()->where('title', 'b-dummy')->orWhere('title', 'nope')->forceDelete())->toBe(0)
            ->and(noteBodiesOf($this->b))->toBe(['b-dummy'])
            ->and(titlesOf($this->b))->toBe(['b-dummy']);
    });

    it("only empties the current tenant's trash", function (): void {
        DB::table('notes')->update(['deleted_at' => now()]);

        Tenancy::initialize($this->a);

        expect(Note::onlyTrashed()->where('body', 'b-dummy')->orWhere('body', 'a-own')->forceDelete())->toBe(1)
            ->and(noteBodiesOf($this->a))->toBe([])
            ->and(noteBodiesOf($this->b))->toBe(['b-dummy']);
    });

    it('keeps updates after `withoutGlobalScopes()` inside the tenant', function (): void {
        Tenancy::initialize($this->a);

        $updated = Post::query()->withoutGlobalScopes()
            ->where('title', 'b-dummy')->orWhere('title', 'a-own')
            ->update(['title' => 'z']);

        expect($updated)->toBe(1)
            ->and(titlesOf($this->a))->toBe(['z'])
            ->and(titlesOf($this->b))->toBe(['b-dummy']);
    });

    it("never updates another tenant's row through `updateOrInsert()`", function (): void {
        // B's row first, so an unconstrained `limit 1` update would hit it.
        Tenancy::runFor($this->b, fn () => Post::query()->create(['title' => 'shared']));
        Tenancy::runFor($this->a, fn () => Post::query()->create(['title' => 'shared']));

        Tenancy::initialize($this->a);

        Post::query()->where('title', 'nope')->orWhere('title', 'shared')
            ->updateOrInsert(['title' => 'shared'], ['title' => 'renamed']);

        expect(titlesOf($this->a))->toBe(['a-own', 'renamed'])
            ->and(titlesOf($this->b))->toBe(['b-dummy', 'shared']);
    });

    it('groups the tenant predicate in `updateFrom()` SQL', function (): void {
        Tenancy::initialize($this->a);

        $builder = Post::query()->where('title', 'x')->orWhere('title', 'y');
        $builder->getQuery()->grammar = new PostgresGrammar(DB::connection());

        $sql = DB::pretend(fn () => $builder->updateFrom(['title' => 'z']))[0]['query'];

        expect($sql)->toContain('where ("title" = \'x\' or "title" = \'y\') and "posts"."tenant_id" = '.$this->a->getKey());
    });

    it('keeps the existing guarantees on these paths', function (): void {
        Tenancy::initialize($this->a);

        $bPost = Tenancy::runFor($this->b, fn () => Post::query()->sole());

        expect(Post::query()->whereKey($bPost->getKey())->forceDelete())->toBe(0)
            ->and(Post::query()->acrossTenants()->where('title', 'b-dummy')->forceDelete())->toBe(1)
            ->and(Tenancy::crossTenant(fn () => Note::query()->where('body', 'b-dummy')->forceDelete()))->toBe(1);
    });

    it('throws on these paths with no tenant in strict mode', function (): void {
        expect(fn () => Note::query()->forceDelete())->toThrow(TenantContextMissing::class)
            ->and(fn () => Post::query()->withoutGlobalScopes()->update(['title' => 'x']))->toThrow(TenantContextMissing::class)
            ->and(fn () => Post::query()->updateOrInsert(['title' => 'x']))->toThrow(TenantContextMissing::class)
            ->and(titlesOf($this->a))->toBe(['a-own'])
            ->and(titlesOf($this->b))->toBe(['b-dummy']);
    });

    it('refuses to truncate while a tenant constraint applies', function (): void {
        expect(fn () => Post::query()->truncate())->toThrow(TenantContextMissing::class);

        Tenancy::initialize($this->a);

        expect(fn () => Post::query()->truncate())->toThrow(UnsupportedTenantQuery::class)
            ->and(fn () => Post::query()->forTenant($this->a)->truncate())->toThrow(UnsupportedTenantQuery::class)
            ->and(titlesOf($this->b))->toBe(['b-dummy']);

        Post::query()->acrossTenants()->truncate();
        Tenancy::crossTenant(fn () => Note::query()->truncate());

        expect(DB::table('posts')->count())->toBe(0)
            ->and(DB::table('notes')->count())->toBe(0);
    });
});

describe('base query builders', function (): void {
    it('keeps writes on `toBase()` and `getQuery()` inside the tenant', function (): void {
        Tenancy::initialize($this->a);

        expect(Post::query()->toBase()->orWhere('title', 'b-dummy')->update(['title' => 'x']))->toBe(1)
            ->and(Post::query()->getQuery()->where('title', 'b-dummy')->delete())->toBe(0)
            ->and(titlesOf($this->a))->toBe(['x'])
            ->and(titlesOf($this->b))->toBe(['b-dummy']);
    });

    it('re-binds a base query built under another tenant', function (): void {
        $query = Tenancy::runFor($this->a, fn () => Post::query()->toBase());

        expect(Tenancy::runFor($this->b, fn () => $query->update(['title' => 'x'])))->toBe(0)
            ->and(titlesOf($this->a))->toBe(['a-own'])
            ->and(titlesOf($this->b))->toBe(['b-dummy']);
    });
});

describe('reusing a builder', function (): void {
    it('throws again on a retry with no tenant', function (): void {
        $query = Note::query();

        expect(fn () => $query->forceDelete())->toThrow(TenantContextMissing::class)
            ->and(fn () => $query->forceDelete())->toThrow(TenantContextMissing::class)
            ->and(DB::table('notes')->count())->toBe(2);
    });

    it('does not keep `crossTenant()` after the callback returns', function (): void {
        $query = Post::query()->withoutGlobalScopes()->where('title', 'b-dummy');

        Tenancy::crossTenant(fn () => $query->toBase()->count());

        Tenancy::initialize($this->a);

        expect($query->update(['title' => 'x']))->toBe(0)
            ->and(titlesOf($this->b))->toBe(['b-dummy']);
    });

    it('follows the tenant that is current when it runs', function (): void {
        $query = Post::query()->withoutGlobalScopes();

        Tenancy::runFor($this->a, fn () => $query->update(['title' => 'a-renamed']));
        Tenancy::runFor($this->b, fn () => $query->update(['title' => 'b-renamed']));

        expect(titlesOf($this->a))->toBe(['a-renamed'])
            ->and(titlesOf($this->b))->toBe(['b-renamed']);
    });

    it('binds a write once a tenant is bound after a lenient write', function (): void {
        config(['tenancy.strict' => false]);

        $query = Note::query()->where('body', 'nope');
        $query->forceDelete();

        Tenancy::initialize($this->a);

        expect($query->orWhere('body', 'b-dummy')->forceDelete())->toBe(0)
            ->and(noteBodiesOf($this->b))->toBe(['b-dummy']);
    });
});

describe('model instances', function (): void {
    it('saves, increments and deletes an instance in its own tenant from anywhere', function (): void {
        $post = Tenancy::runFor($this->a, fn () => Post::query()->sole());

        $post->update(['title' => 'no-context']);
        Tenancy::runFor($this->b, fn () => $post->update(['title' => 'from-b']));
        Tenancy::crossTenant(fn () => $post->update(['title' => 'cross']));

        expect(titlesOf($this->a))->toBe(['cross'])
            ->and(titlesOf($this->b))->toBe(['b-dummy']);

        Tenancy::runFor($this->b, fn () => $post->delete());

        expect(titlesOf($this->a))->toBe([])
            ->and(titlesOf($this->b))->toBe(['b-dummy']);
    });

    it('force-deletes a soft-deleted instance only in its own tenant', function (): void {
        $note = Tenancy::runFor($this->a, fn () => Note::query()->sole());

        Tenancy::runFor($this->b, fn () => $note->forceDelete());

        expect(noteBodiesOf($this->a))->toBe([])
            ->and(noteBodiesOf($this->b))->toBe(['b-dummy']);
    });
});

describe('custom builders', function (): void {
    it('keeps a model with a custom Eloquent builder scoped', function (): void {
        Tenancy::initialize($this->a);

        expect(CustomBuilderPost::query()->titled('b-dummy')->count())->toBe(0)
            ->and(CustomBuilderPost::query()->whereRaw("title = 'b-dummy' OR title = 'nope'")->count())->toBe(0)
            ->and(CustomBuilderPost::query()->where('title', 'b-dummy')->forceDelete())->toBe(0)
            ->and(CustomBuilderPost::query()->titled('a-own')->count())->toBe(1)
            ->and(titlesOf($this->b))->toBe(['b-dummy']);
    });

    it('refuses a model that replaces the base query builder', function (): void {
        Tenancy::initialize($this->a);

        expect(fn () => ReplacedBaseBuilderPost::query()->count())->toThrow(UnsupportedTenantQuery::class);
    });
});
