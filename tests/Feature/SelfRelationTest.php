<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use UbayedTanvir\LaravelTenancy\Exceptions\TenantContextMissing;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Category;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\TenantPivotSchema;

/*
 * Laravel gives the table of a self-relation an alias inside whereHas() and
 * withCount(). The tenant condition must use that alias, or the subquery
 * reads every tenant's rows.
 *
 * Both tenants have a category "root". Only B's has related rows.
 */

beforeEach(function (): void {
    TenantPivotSchema::create();

    $this->a = Tenant::query()->create(['slug' => 'a']);
    $this->b = Tenant::query()->create(['slug' => 'b']);

    Tenancy::runFor($this->a, fn () => Category::query()->create(['code' => 'root']));

    Tenancy::runFor($this->b, function (): void {
        Category::query()->create(['code' => 'root']);
        Category::query()->create([
            'code' => 'child',
            'parent_code' => 'root',
            'attachable_type' => Category::class,
            'attachable_code' => 'root',
            'amount' => 50,
        ]);
        Category::query()->create(['code' => 'grandchild', 'parent_code' => 'child']);
    });

    DB::table('related_categories')->insert(['code' => 'root', 'related_code' => 'child']);
});

describe('existence and aggregates', function (): void {
    it("ignores another tenant's related rows", function (string $relation): void {
        Tenancy::initialize($this->a);

        $root = Category::query()
            ->withCount($relation)
            ->withSum($relation, 'amount')
            ->withExists($relation)
            ->sole();

        expect(Category::query()->whereHas($relation)->count())->toBe(0)
            ->and(Category::query()->doesntHave($relation)->count())->toBe(1)
            ->and(Category::query()->whereRelation($relation, 'amount', 50)->count())->toBe(0)
            ->and((int) $root->getAttribute($relation.'_count'))->toBe(0)
            ->and($root->getAttribute($relation.'_sum_amount'))->toBeNull()
            ->and((bool) $root->getAttribute($relation.'_exists'))->toBeFalse();
    })->with(['children', 'related', 'attached']);

    it("finds the tenant's own related rows", function (string $relation): void {
        Tenancy::initialize($this->b);

        $root = Category::query()->where('code', 'root')->withCount($relation)->withSum($relation, 'amount')->sole();

        expect(Category::query()->whereHas($relation)->where('code', 'root')->count())->toBe(1)
            ->and((int) $root->getAttribute($relation.'_count'))->toBe(1)
            ->and((int) $root->getAttribute($relation.'_sum_amount'))->toBe(50);
    })->with(['children', 'related', 'attached']);

    it("ignores another tenant's parent", function (): void {
        Tenancy::initialize($this->a);

        Category::query()->create(['code' => 'orphan', 'parent_code' => 'child']);

        expect(Category::query()->whereHas('parent')->count())->toBe(0)
            ->and(Category::query()->whereRelation('parent', 'amount', 50)->count())->toBe(0);
    });

    it('keeps nested relations and an OR in the callback inside the tenant', function (): void {
        Tenancy::initialize($this->a);

        $matching = Category::query()->whereHas(
            'children',
            fn (Builder $builder): Builder => $builder->where('code', 'none')->orWhere('amount', '>=', 0),
        );

        expect($matching->count())->toBe(0)
            ->and(Category::query()->whereHas('children.children')->count())->toBe(0);

        Tenancy::initialize($this->b);

        expect(Category::query()->whereHas('children.children')->pluck('code')->all())->toBe(['root']);
    });

    it("still applies the model's other scopes to the related rows", function (): void {
        Tenancy::initialize($this->b);

        Category::query()->where('code', 'child')->sole()->delete();

        expect(Category::query()->whereHas('children')->count())->toBe(0);
    });
});

describe('explicit tenants', function (): void {
    it('follows forTenant() on the related rows', function (): void {
        Tenancy::initialize($this->a);

        $roots = Category::query()->forTenant($this->b)->whereHas(
            'children',
            fn (Builder $builder): Builder => $builder->forTenant($this->b),
        );

        expect($roots->pluck('code')->all())->toBe(['root', 'child']);
    });

    it('reads every tenant inside crossTenant()', function (): void {
        // Both roots match B's child, because they share a code.
        expect(Tenancy::crossTenant(fn (): int => Category::query()->whereHas('children')->count()))->toBe(3);
    });

    it('throws with no tenant bound', function (): void {
        expect(fn (): int => Category::query()->acrossTenants()->whereHas('children')->count())
            ->toThrow(TenantContextMissing::class);
    });
});

it("doesn't pick rows to update by another tenant's related rows", function (): void {
    Tenancy::initialize($this->a);

    expect(Category::query()->whereHas('children')->update(['amount' => 99]))->toBe(0)
        ->and(DB::table('categories')->where('amount', 99)->count())->toBe(0);
})->skip(fn (): bool => DB::getDriverName() === 'mysql', 'MySQL cannot update a table it also reads in a subquery.');
