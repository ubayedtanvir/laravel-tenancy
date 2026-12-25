<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Support\Facades\DB;
use UbayedTanvir\LaravelTenancy\Database\TenantQueryBuilder;
use UbayedTanvir\LaravelTenancy\Exceptions\CrossTenantWriteDenied;
use UbayedTanvir\LaravelTenancy\Exceptions\TenantContextMissing;
use UbayedTanvir\LaravelTenancy\Exceptions\TenantOwnershipImmutable;
use UbayedTanvir\LaravelTenancy\Exceptions\UnsupportedTenantQuery;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Post;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;

/*
 * Builder inserts, upserts and updates while tenant A is active. Tenant B
 * owns one row, which must never change, and no row may be written into B.
 */

beforeEach(function (): void {
    $this->a = Tenant::query()->create(['slug' => 'a']);
    $this->b = Tenant::query()->create(['slug' => 'b']);

    $this->bPost = Tenancy::runFor($this->b, fn () => Post::query()->create(['title' => 'b-secret']));
});

/**
 * @return array<int, array<string, mixed>>
 */
function postRows(): array
{
    return DB::table('posts')->orderBy('id')->get(['tenant_id', 'title'])->map(fn (object $row): array => (array) $row)->all();
}

describe('stamping inserted rows', function (): void {
    it('stamps the current tenant on every builder insert', function (Closure $insert): void {
        Tenancy::initialize($this->a);

        $insert(Post::query());

        expect(DB::table('posts')->where('title', '!=', 'b-secret')->pluck('tenant_id')->unique()->all())->toBe([$this->a->getKey()]);
    })->with([
        'insert one row' => fn (Builder $query) => $query->insert(['title' => 'x']),
        'insert many rows' => fn (Builder $query) => $query->insert([['title' => 'x'], ['title' => 'y']]),
        'insertGetId' => fn (Builder $query) => $query->insertGetId(['title' => 'x']),
        'insertOrIgnore' => fn (Builder $query) => $query->insertOrIgnore([['title' => 'x'], ['title' => 'y']]),
        'insertOrIgnoreReturning' => fn (Builder $query) => DB::getDriverName() === 'mysql'
            ? test()->markTestSkipped('MySQL cannot return the inserted rows.')
            : $query->insertOrIgnoreReturning([['title' => 'x']], ['id']),
        'upsert' => fn (Builder $query) => $query->upsert([['title' => 'x']], ['id'], ['title']),
        'a null tenant column' => fn (Builder $query) => $query->insert(['title' => 'x', 'tenant_id' => null]),
        'toBase()' => fn (Builder $query) => $query->toBase()->insert(['title' => 'x']),
        'getQuery()' => fn (Builder $query) => $query->getQuery()->insert(['title' => 'x']),
        'the updateOrInsert insert branch' => fn (Builder $query) => $query->updateOrInsert(['title' => 'x']),
    ]);

    it('accepts the current tenant given as a string or int, in any column order', function (): void {
        Tenancy::initialize($this->a);

        Post::query()->insert([
            ['title' => 'x', 'tenant_id' => (string) $this->a->getKey()],
            ['tenant_id' => $this->a->getKey(), 'title' => 'y'],
        ]);

        expect(postRows())->toBe([
            ['tenant_id' => $this->b->getKey(), 'title' => 'b-secret'],
            ['tenant_id' => $this->a->getKey(), 'title' => 'x'],
            ['tenant_id' => $this->a->getKey(), 'title' => 'y'],
        ]);
    });

    it('stamps the tenant chosen with forTenant()', function (): void {
        Tenancy::initialize($this->a);

        Post::query()->forTenant($this->b)->insert(['title' => 'for-b']);

        expect(DB::table('posts')->where('title', 'for-b')->value('tenant_id'))->toBe($this->b->getKey());
    });

    it('leaves rows as given with acrossTenants() and inside crossTenant()', function (): void {
        Tenancy::initialize($this->a);

        Post::query()->acrossTenants()->insert(['title' => 'across', 'tenant_id' => $this->b->getKey()]);
        Tenancy::crossTenant(fn () => Post::query()->insert(['title' => 'cross', 'tenant_id' => $this->b->getKey()]));

        expect(DB::table('posts')->whereIn('title', ['across', 'cross'])->pluck('tenant_id')->all())
            ->toBe([$this->b->getKey(), $this->b->getKey()]);
    });

    it('refuses a builder insert with no tenant in strict mode', function (): void {
        expect(fn () => Post::query()->insert(['title' => 'x']))->toThrow(TenantContextMissing::class)
            ->and(postRows())->toHaveCount(1);
    });
});

describe('inserting into another tenant', function (): void {
    it('refuses a row for another tenant and stores nothing', function (Closure $insert): void {
        Tenancy::initialize($this->a);

        expect(fn () => $insert(Post::query(), $this->b->getKey()))->toThrow(CrossTenantWriteDenied::class)
            ->and(postRows())->toBe([['tenant_id' => $this->b->getKey(), 'title' => 'b-secret']]);
    })->with([
        'insert' => fn (Builder $query, int $b) => $query->insert(['title' => 'planted', 'tenant_id' => $b]),
        'a later row' => fn (Builder $query, int $b) => $query->insert([['title' => 'ok', 'tenant_id' => null], ['title' => 'planted', 'tenant_id' => $b]]),
        'a qualified column' => fn (Builder $query, int $b) => $query->insert(['title' => 'planted', 'posts.tenant_id' => $b]),
        'an uppercase column' => fn (Builder $query, int $b) => $query->insert(['title' => 'planted', 'TENANT_ID' => $b]),
        'a raw value' => fn (Builder $query, int $b) => $query->insert(['title' => 'planted', 'tenant_id' => DB::raw((string) $b)]),
        'insertGetId' => fn (Builder $query, int $b) => $query->insertGetId(['title' => 'planted', 'tenant_id' => $b]),
        'insertOrIgnore' => fn (Builder $query, int $b) => $query->insertOrIgnore(['title' => 'planted', 'tenant_id' => $b]),
        'insertOrIgnoreReturning' => fn (Builder $query, int $b) => $query->insertOrIgnoreReturning([['title' => 'planted', 'tenant_id' => $b]], ['id']),
        'upsert' => fn (Builder $query, int $b) => $query->upsert([['title' => 'planted', 'tenant_id' => $b]], ['id'], ['title']),
        'updateOrInsert' => fn (Builder $query, int $b) => $query->updateOrInsert(['title' => 'planted', 'tenant_id' => $b]),
    ]);

    it('refuses rows with different columns, which would shift a value into the tenant column', function (Closure $insert): void {
        Tenancy::initialize($this->a);

        $rows = [['title' => 'ok'], ['created_at' => (string) $this->b->getKey()]];

        expect(fn () => $insert(Post::query(), $rows))->toThrow(UnsupportedTenantQuery::class)
            ->and(postRows())->toBe([['tenant_id' => $this->b->getKey(), 'title' => 'b-secret']]);
    })->with([
        'insert' => fn (Builder $query, array $rows) => $query->insert($rows),
        'insertOrIgnore' => fn (Builder $query, array $rows) => $query->insertOrIgnore($rows),
        'insertOrIgnoreReturning' => fn (Builder $query, array $rows) => $query->insertOrIgnoreReturning($rows, ['id']),
        'upsert' => fn (Builder $query, array $rows) => $query->toBase()->upsert($rows, ['id'], ['title']),
    ]);

    it('refuses an insert from a subquery unless tenancy is lifted', function (): void {
        Tenancy::initialize($this->a);

        expect(fn () => Post::query()->insertUsing(['title'], DB::table('posts')->select('title')))->toThrow(UnsupportedTenantQuery::class)
            ->and(fn () => Post::query()->insertOrIgnoreUsing(['title'], DB::table('posts')->select('title')))->toThrow(UnsupportedTenantQuery::class);

        Post::query()->acrossTenants()->insertUsing(['title', 'tenant_id'], DB::table('posts')->select('title', 'tenant_id'));

        expect(postRows())->toHaveCount(2);
    });
});

describe('upserts', function (): void {
    it('leaves a row of another tenant unchanged when the unique key matches it', function (?array $update): void {
        Tenancy::initialize($this->a);

        Post::query()->upsert([['id' => $this->bPost->getKey(), 'title' => 'pwned']], ['id'], $update);

        expect(postRows())->toBe([['tenant_id' => $this->b->getKey(), 'title' => 'b-secret']]);
    })->with([
        'a column list' => [['title']],
        'the default columns' => [fn (): null => null],
        'a value' => [['title' => 'pwned']],
        'a raw value' => [fn (): array => ['title' => DB::raw("'pwned'")]],
        'the tenant column' => [['tenant_id', 'title']],
    ]);

    it("updates the tenant's own row and inserts new rows", function (): void {
        Tenancy::initialize($this->a);

        $own = Post::query()->create(['title' => 'before']);

        $affected = Post::query()->upsert([
            ['id' => $own->getKey(), 'title' => 'after'],
            ['id' => 100, 'title' => 'new'],
        ], ['id'], ['title']);

        // MySQL counts an updated row twice.
        expect($affected)->toBe(DB::getDriverName() === 'mysql' ? 3 : 2)
            ->and(Post::query()->orderBy('id')->pluck('title', 'id')->all())->toBe([$own->getKey() => 'after', 100 => 'new']);
    });

    it("binds values and raw expressions in the update clause to the tenant's row", function (): void {
        Tenancy::initialize($this->a);

        $own = Post::query()->create(['title' => 'before']);

        Post::query()->upsert([['id' => $own->getKey(), 'title' => 'ignored']], ['id'], ['title' => 'value']);
        $value = $own->fresh()?->title;

        Post::query()->upsert([['id' => $own->getKey(), 'title' => 'ignored']], ['id'], ['title' => DB::raw('upper(posts.title)')]);

        expect($value)->toBe('value')
            ->and($own->fresh()?->title)->toBe('VALUE');
    });

    it('refuses an update clause that moves rows to another tenant', function (): void {
        Tenancy::initialize($this->a);

        $own = Post::query()->create(['title' => 'mine']);

        expect(fn () => Post::query()->upsert([['id' => $own->getKey(), 'title' => 'x']], ['id'], ['tenant_id' => $this->b->getKey()]))
            ->toThrow(TenantOwnershipImmutable::class)
            ->and($own->fresh()?->tenant_id)->toBe($this->a->getKey());
    });

    it('upserts across tenants as given with acrossTenants()', function (): void {
        Tenancy::initialize($this->a);

        Post::query()->acrossTenants()->upsert([['id' => $this->bPost->getKey(), 'title' => 'admin', 'tenant_id' => $this->b->getKey()]], ['id'], ['title']);

        expect(postRows())->toBe([['tenant_id' => $this->b->getKey(), 'title' => 'admin']]);
    });

    it('limits the update clause to the tenant in every grammar', function (string $grammar, string $sql): void {
        /** @var Connection $connection */
        $connection = DB::connection();

        /** @var Grammar $instance */
        $instance = new $grammar($connection);

        $query = new TenantQueryBuilder($connection, $instance, $connection->getPostProcessor())
            ->forTenantModel(Post::class, 'posts.tenant_id')
            ->from('posts');

        Tenancy::initialize($this->a);

        $log = $connection->pretend(fn () => $query->upsert([['id' => 1, 'title' => 'x']], ['id'], ['title', 'updated_at' => 'now']));

        expect($log[0]['query'])->toEndWith(str_replace('{tenant}', (string) $this->a->getKey(), $sql));
    })->with([
        'mysql' => [MySqlGrammar::class, "`title` = case when `posts`.`tenant_id` = {tenant} then values(`title`) else `posts`.`title` end, `updated_at` = case when `posts`.`tenant_id` = {tenant} then 'now' else `posts`.`updated_at` end"],
        'pgsql' => [PostgresGrammar::class, '"title" = case when "posts"."tenant_id" = {tenant} then "excluded"."title" else "posts"."title" end, "updated_at" = case when "posts"."tenant_id" = {tenant} then \'now\' else "posts"."updated_at" end'],
        'sqlsrv' => [SqlServerGrammar::class, "when matched then update set [title] = case when [posts].[tenant_id] = {tenant} then [laravel_source].[title] else [posts].[title] end, [updated_at] = case when [posts].[tenant_id] = {tenant} then 'now' else [posts].[updated_at] end when not matched then insert ([id], [tenant_id], [title]) values ([id], [tenant_id], [title]);"],
    ]);

    it('refuses an upsert with a grammar it cannot limit to the tenant', function (): void {
        /** @var Connection $connection */
        $connection = DB::connection();

        $query = new TenantQueryBuilder($connection, new Grammar($connection), $connection->getPostProcessor())
            ->forTenantModel(Post::class, 'posts.tenant_id')
            ->from('posts');

        Tenancy::initialize($this->a);

        expect(fn () => $query->upsert([['id' => 1, 'title' => 'x']], ['id'], ['title']))->toThrow(UnsupportedTenantQuery::class);
    });
});

describe('moving rows to another tenant', function (): void {
    it('refuses an update that sets another tenant', function (Closure $update): void {
        Tenancy::initialize($this->a);

        $own = Post::query()->create(['title' => 'mine']);

        expect(fn () => $update(Post::query(), $this->b->getKey()))->toThrow(TenantOwnershipImmutable::class)
            ->and($own->fresh()?->tenant_id)->toBe($this->a->getKey());
    })->with([
        'update' => fn (Builder $query, int $b) => $query->update(['tenant_id' => $b]),
        'a qualified column' => fn (Builder $query, int $b) => $query->update(['posts.tenant_id' => $b]),
        'toBase()' => fn (Builder $query, int $b) => $query->toBase()->update(['tenant_id' => $b]),
        'increment extra columns' => fn (Builder $query, int $b) => $query->increment('id', 0, ['tenant_id' => $b]),
        'updateOrInsert' => fn (Builder $query, int $b) => $query->updateOrInsert(['title' => 'mine'], ['tenant_id' => $b]),
        'a raw value' => fn (Builder $query, int $b) => $query->update(['tenant_id' => DB::raw((string) $b)]),
    ]);

    it('allows the current tenant in an update', function (): void {
        Tenancy::initialize($this->a);

        $own = Post::query()->create(['title' => 'mine']);

        Post::query()->update(['tenant_id' => (string) $this->a->getKey(), 'title' => 'renamed']);

        expect($own->fresh()?->title)->toBe('renamed');
    });

    it('moves rows deliberately inside crossTenant() and with acrossTenants()', function (): void {
        $own = Tenancy::runFor($this->a, fn () => Post::query()->create(['title' => 'mine']));

        Tenancy::initialize($this->a);
        Tenancy::crossTenant(fn () => Post::query()->whereKey($own->getKey())->update(['tenant_id' => $this->b->getKey()]));
        Post::query()->acrossTenants()->whereKey($own->getKey())->update(['tenant_id' => $this->a->getKey()]);

        expect($own->fresh()?->tenant_id)->toBe($this->a->getKey());
    });
});

describe('quiet saves', function (): void {
    it('stamps the current tenant without model events', function (Closure $create): void {
        Tenancy::initialize($this->a);

        $post = $create();

        expect($post->tenant_id)->toBe($this->a->getKey())
            ->and(DB::table('posts')->where('id', $post->getKey())->value('tenant_id'))->toBe($this->a->getKey());
    })->with([
        'createQuietly' => fn (): Post => Post::query()->createQuietly(['title' => 'q']),
        'saveQuietly' => function (): Post {
            $post = new Post(['title' => 'q']);
            $post->saveQuietly();

            return $post;
        },
        'withoutEvents' => fn (): Post => Post::withoutEvents(fn (): Post => Post::query()->create(['title' => 'q'])),
    ]);

    it('refuses a quiet save into another tenant', function (): void {
        Tenancy::initialize($this->a);

        $post = new Post(['title' => 'planted']);
        $post->tenant_id = $this->b->getKey();

        expect(fn () => $post->saveQuietly())->toThrow(CrossTenantWriteDenied::class)
            ->and(postRows())->toHaveCount(1);
    });

    it('refuses a quiet save that moves a row to another tenant', function (): void {
        Tenancy::initialize($this->a);

        $post = Post::query()->create(['title' => 'mine']);
        $post->tenant_id = $this->b->getKey();

        expect(fn () => $post->saveQuietly())->toThrow(TenantOwnershipImmutable::class)
            ->and($post->fresh()?->tenant_id)->toBe($this->a->getKey());
    });
});
