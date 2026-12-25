<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Comment;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\CustomBuilderPost;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Note;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Post;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Role;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\User;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues\TouchPostJob;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\TenantPivotSchema;

/*
 * Standard Laravel APIs must keep working on tenant-scoped models and
 * tenant pivot relations, and must stay inside the current tenant.
 */

beforeEach(function (): void {
    TenantPivotSchema::create();

    $this->a = Tenant::query()->create(['slug' => 'a']);
    $this->b = Tenant::query()->create(['slug' => 'b']);

    Tenancy::runFor($this->b, function (): void {
        $post = Post::query()->create(['title' => 'b1']);
        Comment::query()->create(['post_id' => $post->getKey(), 'body' => 'b-comment']);
    });

    Tenancy::initialize($this->a);
});

/**
 * @return list<string>
 */
function bTitles(): array
{
    return DB::table('posts')->where('tenant_id', Tenant::query()->where('slug', 'b')->value('id'))->orderBy('id')->pluck('title')->all();
}

describe('creating and finding', function (): void {
    it('creates, finds and stamps rows', function (): void {
        $post = Post::query()->create(['title' => 'a1']);

        expect($post->tenant_id)->toBe($this->a->getKey())
            ->and(Post::query()->find($post->getKey())?->title)->toBe('a1')
            ->and(Post::query()->whereKey($post->getKey())->sole()->title)->toBe('a1')
            ->and(fn () => Post::query()->findOrFail(1))->toThrow(ModelNotFoundException::class);
    });

    it('supports firstOrCreate, updateOrCreate and firstOrNew', function (): void {
        $created = Post::query()->firstOrCreate(['title' => 'b1']);
        $updated = Post::query()->updateOrCreate(['title' => 'b1'], ['title' => 'renamed']);
        $new = Post::query()->firstOrNew(['title' => 'never']);

        expect($created->tenant_id)->toBe($this->a->getKey())
            ->and($updated->is($created))->toBeTrue()
            ->and($new->exists)->toBeFalse()
            ->and(bTitles())->toBe(['b1']);
    });

    it('supports insert, upsert and createMany through relations', function (): void {
        $post = Post::query()->create(['title' => 'a1']);

        $post->comments()->createMany([['body' => 'one'], ['body' => 'two']]);

        expect($post->comments()->pluck('body')->all())->toBe(['one', 'two'])
            ->and(Comment::query()->count())->toBe(2);
    });

    it('replicates and saves a copy in the same tenant', function (): void {
        $copy = Post::query()->create(['title' => 'a1'])->replicate();
        $copy->save();

        expect(Post::query()->count())->toBe(2)
            ->and($copy->tenant_id)->toBe($this->a->getKey());
    });
});

describe('reading', function (): void {
    beforeEach(function (): void {
        Post::factory()->count(5)->create();
    });

    it('paginates with the right totals', function (): void {
        expect(Post::query()->paginate(2)->total())->toBe(5)
            ->and(Post::query()->simplePaginate(2)->count())->toBe(2)
            ->and(Post::query()->orderBy('id')->cursorPaginate(2)->count())->toBe(2);
    });

    it('chunks, lazily loads and iterates a cursor', function (): void {
        $chunked = 0;
        Post::query()->chunkById(2, function ($posts) use (&$chunked): void {
            $chunked += $posts->count();
        });

        expect($chunked)->toBe(5)
            ->and(Post::query()->lazy(2)->count())->toBe(5)
            ->and(iterator_count(Post::query()->cursor()))->toBe(5)
            ->and(Post::query()->lazyById(2)->count())->toBe(5);
    });

    it('aggregates within the tenant', function (): void {
        expect(Post::query()->count())->toBe(5)
            ->and(Post::query()->max('id'))->toBeGreaterThan(1)
            ->and(Post::query()->exists())->toBeTrue()
            ->and(Post::query()->where('title', 'b1')->doesntExist())->toBeTrue()
            ->and(Post::query()->value('tenant_id'))->toBe($this->a->getKey());
    });

    it('keeps grouped, negated and conditional wheres correct', function (): void {
        $first = Post::query()->orderBy('id')->firstOrFail();

        $query = Post::query()
            ->where(fn (Builder $query) => $query->whereKey($first->getKey())->orWhere('title', 'b1'))
            ->whereNot('title', 'missing')
            ->when(value: true, callback: fn (Builder $query) => $query->whereNotNull('title'));

        expect($query->pluck('id')->all())->toBe([$first->getKey()]);
    });

    it('uses Eloquent subqueries and unions inside the tenant', function (): void {
        $posts = Post::query()->whereIn('id', Post::query()->select('id'))->count();
        $union = Post::query()->select('title')->union(Post::query()->select('title'))->get();

        expect($posts)->toBe(5)
            ->and($union->pluck('title'))->not->toContain('b1');
    });

    it('joins another tenant-scoped table without ambiguity', function (): void {
        $post = Post::query()->firstOrFail();
        Comment::query()->create(['post_id' => $post->getKey(), 'body' => 'a-comment']);

        $bodies = Post::query()
            ->join('comments', 'comments.post_id', '=', 'posts.id')
            ->pluck('comments.body')
            ->all();

        expect($bodies)->toBe(['a-comment']);
    });
});

describe('relations', function (): void {
    it('eager loads, counts and filters relations', function (): void {
        $post = Post::query()->create(['title' => 'a1']);
        $post->comments()->create(['body' => 'a-comment']);

        $loaded = Post::query()->with('comments')->withCount('comments')->whereHas('comments')->sole();

        expect($loaded->comments->pluck('body')->all())->toBe(['a-comment'])
            ->and($loaded->comments_count)->toBe(1)
            ->and(Post::query()->whereHas('comments', fn (Builder $query) => $query->where('body', 'b-comment'))->count())->toBe(0);
    });

    it('updates and deletes through a has-many relation', function (): void {
        $post = Post::query()->create(['title' => 'a1']);
        $post->comments()->create(['body' => 'a-comment']);

        $post->comments()->update(['body' => 'edited']);
        $post->comments()->delete();

        expect(Comment::query()->count())->toBe(0)
            ->and(DB::table('comments')->where('body', 'b-comment')->exists())->toBeTrue();
    });

    it('associates a belongs-to relation', function (): void {
        $post = Post::query()->create(['title' => 'a1']);
        $comment = new Comment(['body' => 'orphan']);
        $comment->post()->associate($post)->save();

        expect($comment->post?->is($post))->toBeTrue();
    });
});

describe('writing', function (): void {
    it('updates, increments and touches a query', function (): void {
        Post::query()->create(['title' => 'a1']);

        expect(Post::query()->where('title', 'a1')->update(['title' => 'a2']))->toBe(1)
            ->and(Post::query()->increment('id', 100))->toBe(1);

        // MySQL counts only the rows a query changes.
        $this->travel(1)->minutes();

        expect(Post::query()->touch())->toBe(1)
            ->and(bTitles())->toBe(['b1']);
    });

    it('destroys models by key only in the tenant', function (): void {
        $mine = Post::query()->create(['title' => 'a1']);
        $theirs = DB::table('posts')->where('tenant_id', $this->b->getKey())->value('id');

        expect(Post::destroy([$mine->getKey(), $theirs]))->toBe(1)
            ->and(bTitles())->toBe(['b1']);
    });

    it('soft deletes, restores and force deletes', function (): void {
        $note = Note::query()->create(['body' => 'a-note']);

        $note->delete();
        expect(Note::query()->count())->toBe(0)
            ->and(Note::withTrashed()->count())->toBe(1);

        Note::onlyTrashed()->restore();
        expect(Note::query()->count())->toBe(1);

        $note->refresh()->forceDelete();
        expect(Note::withTrashed()->count())->toBe(0);
    });

    it('upserts rows for the current tenant', function (): void {
        Post::query()->upsert([['id' => 100, 'title' => 'up', 'tenant_id' => $this->a->getKey()]], ['id'], ['title']);

        expect(Post::query()->find(100)?->title)->toBe('up');
    });
});

describe('Laravel integrations', function (): void {
    it('resolves route model bindings inside the tenant only', function (): void {
        $mine = Post::query()->create(['title' => 'a1']);
        $theirs = DB::table('posts')->where('tenant_id', $this->b->getKey())->value('id');

        Route::get('/posts/{post}', fn (Post $post) => $post->title)->middleware('web');

        $this->get("/posts/{$mine->getKey()}")->assertOk()->assertSee('a1');
        $this->get("/posts/{$theirs}")->assertNotFound();
    });

    it('restores and updates a model carried by a queued job', function (): void {
        $post = Post::query()->create(['title' => 'a1']);

        dispatch_sync(new TouchPostJob($post));

        expect($post->refresh()->title)->toBe('a1-touched')
            ->and(bTitles())->toBe(['b1']);
    });

    it('works with a custom Eloquent builder', function (): void {
        CustomBuilderPost::query()->create(['title' => 'mine']);

        expect(CustomBuilderPost::query()->titled('mine')->count())->toBe(1)
            ->and(CustomBuilderPost::query()->titled('b1')->count())->toBe(0);
    });

    it('leaves the query builder for plain tables untouched', function (): void {
        expect(DB::table('posts')->count())->toBe(1)
            ->and(DB::table('posts')->where('title', 'b1')->update(['title' => 'b2']))->toBe(1);
    });
});

describe('tenant pivot relations', function (): void {
    beforeEach(function (): void {
        $this->user = User::query()->create(['name' => 'u1']);
        $this->admin = Role::query()->create(['name' => 'admin']);
        $this->viewer = Role::query()->create(['name' => 'viewer']);
    });

    it('supports attach with attributes, sync with pivot data and syncWithoutDetaching', function (): void {
        $this->user->roles()->attach($this->admin, ['level' => 'owner']);
        $this->user->roles()->sync([$this->viewer->getKey() => ['level' => 'read']]);
        $this->user->roles()->syncWithoutDetaching([$this->admin->getKey()]);

        expect($this->user->roles()->orderBy('roles.id')->pluck('name')->all())->toBe(['admin', 'viewer'])
            ->and($this->user->roles()->where('name', 'viewer')->sole()->pivot->level)->toBe('read');
    });

    it('supports syncWithPivotValues, wherePivot, wherePivotIn and orderByPivot', function (): void {
        $this->user->roles()->syncWithPivotValues([$this->admin->getKey(), $this->viewer->getKey()], ['level' => 'x']);
        $this->user->roles()->updateExistingPivot($this->viewer, ['level' => 'y']);

        expect($this->user->roles()->wherePivot('level', 'y')->pluck('name')->all())->toBe(['viewer'])
            ->and($this->user->roles()->wherePivotIn('level', ['x', 'y'])->count())->toBe(2)
            ->and($this->user->roles()->orderByPivot('level', 'desc')->pluck('name')->all())->toBe(['viewer', 'admin']);
    });

    it('supports a custom accessor and pivot timestamps', function (): void {
        $this->user->memberships()->attach($this->admin, ['level' => 'owner']);
        $this->user->memberships()->updateExistingPivot($this->admin, ['level' => 'member']);

        $membership = $this->user->memberships()->sole()->membership;

        expect($membership->level)->toBe('member')
            ->and($membership->created_at)->not->toBeNull()
            ->and($membership->updated_at)->not->toBeNull();
    });

    it('creates related models through the relation', function (): void {
        $role = $this->user->roles()->create(['name' => 'auditor'], ['level' => 'low']);
        $this->user->roles()->save($this->admin, ['level' => 'high']);

        expect($this->user->roles()->count())->toBe(2)
            ->and($this->user->roles()->whereKey($role->getKey())->sole()->pivot->level)->toBe('low')
            ->and(DB::table('role_user')->pluck('tenant_id')->unique()->all())->toBe([$this->a->getKey()]);
    });

    it('loads the inverse side, nested eager loads and paginates', function (): void {
        $this->user->roles()->attach([$this->admin->getKey(), $this->viewer->getKey()]);

        expect($this->admin->users()->pluck('name')->all())->toBe(['u1'])
            ->and(Role::query()->with('users.roles')->find($this->admin->getKey())?->users->first()?->roles)->toHaveCount(2)
            ->and($this->user->roles()->paginate(1)->total())->toBe(2)
            ->and($this->user->roles()->firstOrCreate(['name' => 'admin'])->is($this->admin))->toBeTrue();
    });

    it('toggles, detaches all and reports changes', function (): void {
        $this->user->roles()->attach($this->admin);

        $changes = $this->user->roles()->toggle([$this->admin->getKey(), $this->viewer->getKey()]);
        $detached = $this->user->roles()->detach();

        expect($changes)->toBe(['attached' => [$this->viewer->getKey()], 'detached' => [$this->admin->getKey()]])
            ->and($detached)->toBe(1)
            ->and($this->user->roles()->count())->toBe(0);
    });
});
