<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use UbayedTanvir\LaravelTenancy\Database\TenantMorphPivot;
use UbayedTanvir\LaravelTenancy\Database\TenantPivot;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Category;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Comment;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\LegacyPost;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Note;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Post;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\RoleUser;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Taggable;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\TenantPivotSchema;

beforeEach(function (): void {
    // The audit inspects every loaded tenant model, so create the tables of
    // fixtures other tests may have loaded in this process.
    TenantPivotSchema::create();

    class_exists(Post::class);
    class_exists(Comment::class);
    class_exists(Category::class);
    class_exists(LegacyPost::class);
    class_exists(Note::class);
    class_exists(RoleUser::class);
    class_exists(Taggable::class);

    // member_roles is a pivot served by the package's default pivot model.
    config(['tenancy.audit.ignore_tables' => ['tenant_user', 'member_roles']]);
});

it('passes a correctly isolated schema', function (): void {
    $this->artisan('tenancy:audit')->assertSuccessful();
});

it('does not audit the default pivot models as tables of their own', function (): void {
    class_exists(TenantPivot::class);
    class_exists(TenantMorphPivot::class);

    $this->artisan('tenancy:audit')->assertSuccessful();
});

it('flags a table with the tenant column but no trait', function (): void {
    Schema::create('audit_logs', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->foreignId('tenant_id');
        $blueprint->timestamps();
    });

    $this->artisan('tenancy:audit')
        ->expectsOutputToContain('audit_logs')
        ->assertFailed();
});

it('flags a non-composite unique index on a scoped table', function (): void {
    Schema::drop('posts');
    Schema::create('posts', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->tenant();
        $blueprint->string('number');
        $blueprint->unique('number');   // not composite with tenant_id
        $blueprint->timestamps();
    });

    $this->artisan('tenancy:audit')->assertFailed();
});

it('flags a scoped table missing its tenant index', function (): void {
    Schema::drop('posts');
    Schema::create('posts', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->tenantKey();        // column only — no index, no foreign key
        $blueprint->string('title')->nullable();
        $blueprint->timestamps();
    });

    $this->artisan('tenancy:audit', ['--fail-on' => 'warn'])->assertFailed();
});

it('fails when strict mode is disabled and --fail-on=warn', function (): void {
    config(['tenancy.strict' => false]);

    $this->artisan('tenancy:audit', ['--fail-on' => 'warn'])->assertFailed();
});

it('emits machine-readable JSON', function (): void {
    Schema::create('audit_logs', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->foreignId('tenant_id');
        $blueprint->timestamps();
    });

    $this->artisan('tenancy:audit', ['--json' => true])->assertFailed();
});

it('warns about a foreign key to a scoped table without the tenant column', function (): void {
    Schema::drop('comments');
    Schema::create('comments', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->tenant();
        $blueprint->foreignId('post_id')->constrained();
        $blueprint->string('body')->nullable();
        $blueprint->timestamps();
    });

    $this->artisan('tenancy:audit')
        ->expectsOutputToContain('Foreign key on [comments] (post_id) references scoped table [posts] without the tenant column')
        ->expectsOutputToContain("Use `\$table->tenantForeign('post_id', 'posts', 'id');`, and add `\$table->unique(['tenant_id', 'id']);` to [posts].")
        ->assertSuccessful();
});

it('passes a foreign key added with tenantForeign()', function (): void {
    Schema::drop('comments');
    Schema::table('posts', function (Blueprint $blueprint): void {
        $blueprint->unique(['tenant_id', 'id']);
    });
    Schema::create('comments', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->tenant();
        $blueprint->foreignId('post_id');
        $blueprint->tenantForeign('post_id');
        $blueprint->string('body')->nullable();
        $blueprint->timestamps();
    });

    $this->artisan('tenancy:audit')
        ->doesntExpectOutputToContain('references scoped table')
        ->assertSuccessful();
});

it('does not warn about a foreign key to a table that is not scoped', function (): void {
    Schema::drop('comments');
    Schema::create('comments', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->tenant();
        $blueprint->foreignId('post_id');
        $blueprint->foreignId('user_id')->constrained();
        $blueprint->string('body')->nullable();
        $blueprint->timestamps();
    });

    $this->artisan('tenancy:audit')
        ->doesntExpectOutputToContain('references scoped table')
        ->assertSuccessful();
});
