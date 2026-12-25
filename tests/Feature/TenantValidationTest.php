<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use UbayedTanvir\LaravelTenancy\Exceptions\TenancyException;
use UbayedTanvir\LaravelTenancy\Exceptions\TenantContextMissing;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\LegacyPost;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Post;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\StringTenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\User;
use UbayedTanvir\LaravelTenancy\Validation\Rules\ExistsInTenant;
use UbayedTanvir\LaravelTenancy\Validation\Rules\UniqueInTenant;

beforeEach(function (): void {
    $this->a = Tenant::query()->create(['slug' => 'a']);
    $this->b = Tenant::query()->create(['slug' => 'b']);

    $this->aPost = Tenancy::runFor($this->a, fn () => Post::query()->create(['title' => 'a-row']));
    $this->bPost = Tenancy::runFor($this->b, fn () => Post::query()->create(['title' => 'b-row']));

    Tenancy::initialize($this->a);
});

/**
 * @param  array<string, mixed>  $data
 * @param  array<string, mixed>  $rules
 */
function passes(array $data, array $rules): bool
{
    return Validator::make($data, $rules)->passes();
}

describe('existsInTenant', function (): void {
    it("accepts the current tenant's row and refuses another tenant's", function (): void {
        $rules = ['post_id' => ['required', Rule::existsInTenant(Post::class, 'id')]];

        expect(passes(['post_id' => $this->aPost->id], $rules))->toBeTrue()
            ->and(passes(['post_id' => $this->bPost->id], $rules))->toBeFalse();
    });

    it("refuses another tenant's row in an array of ids", function (): void {
        $rules = ['post_ids' => ['array', Rule::existsInTenant(Post::class, 'id')]];

        expect(passes(['post_ids' => [$this->aPost->id]], $rules))->toBeTrue()
            ->and(passes(['post_ids' => [$this->aPost->id, $this->bPost->id]], $rules))->toBeFalse();
    });

    it('guesses the column from the attribute, as exists does', function (): void {
        $rules = ['title' => [Rule::existsInTenant(Post::class)]];

        expect(passes(['title' => 'a-row'], $rules))->toBeTrue()
            ->and(passes(['title' => 'b-row'], $rules))->toBeFalse();
    });

    it('takes a table name and checks the configured tenant column', function (): void {
        $rules = ['post_id' => [Rule::existsInTenant('posts', 'id')]];

        expect(passes(['post_id' => $this->aPost->id], $rules))->toBeTrue()
            ->and(passes(['post_id' => $this->bPost->id], $rules))->toBeFalse();
    });

    it('keeps the conditions added to it', function (): void {
        $rules = ['post_id' => [Rule::existsInTenant(Post::class, 'id')->where('title', 'other')]];

        expect(passes(['post_id' => $this->aPost->id], $rules))->toBeFalse();
    });

    it('is the class the macro returns', function (): void {
        expect(Rule::existsInTenant(Post::class))->toBeInstanceOf(ExistsInTenant::class)
            ->and(new ExistsInTenant(Post::class, 'id')->toArray())->toBe(['exists', 'posts', 'id']);
    });
});

describe('uniqueInTenant', function (): void {
    it("ignores other tenants' values", function (): void {
        $rules = ['title' => ['required', Rule::uniqueInTenant(Post::class)]];

        expect(passes(['title' => 'b-row'], $rules))->toBeTrue()
            ->and(passes(['title' => 'a-row'], $rules))->toBeFalse();
    });

    it('ignores the given model', function (): void {
        expect(passes(['title' => 'a-row'], ['title' => [Rule::uniqueInTenant(Post::class)->ignore($this->aPost)]]))->toBeTrue()
            ->and(passes(['title' => 'a-row'], ['title' => [Rule::uniqueInTenant(Post::class)->ignore($this->aPost->id)]]))->toBeTrue();
    });

    it('binds the ignored id as a value, not a reference to another field', function (): void {
        $rules = ['title' => [Rule::uniqueInTenant(Post::class)->ignore('[other]', 'title')]];

        expect(passes(['title' => 'a-row', 'other' => 'a-row'], $rules))->toBeFalse();
    });

    it('is the class the macro returns', function (): void {
        expect(Rule::uniqueInTenant(Post::class))->toBeInstanceOf(UniqueInTenant::class)
            ->and(new UniqueInTenant(Post::class, 'title')->toArray())->toBe(['unique', 'posts', 'title']);
    });
});

describe('the tenant constraint', function (): void {
    it('is the tenant current when validation runs, not when the rule was built', function (): void {
        $rules = ['post_id' => [Rule::existsInTenant(Post::class, 'id')]];

        Tenancy::end();
        Tenancy::initialize($this->b);

        expect(passes(['post_id' => $this->bPost->id], $rules))->toBeTrue()
            ->and(passes(['post_id' => $this->aPost->id], $rules))->toBeFalse();
    });

    it('throws with no tenant bound in strict mode', function (): void {
        Tenancy::end();

        passes(['post_id' => $this->aPost->id], ['post_id' => [Rule::existsInTenant(Post::class, 'id')]]);
    })->throws(TenantContextMissing::class);

    it('sees every tenant inside crossTenant(), as the model does', function (): void {
        $rules = ['post_id' => [Rule::existsInTenant(Post::class, 'id')]];

        expect(Tenancy::crossTenant(fn (): bool => passes(['post_id' => $this->bPost->id], $rules)))->toBeTrue();
    });

    it("uses the model's own tenant column", function (): void {
        $own = LegacyPost::query()->create(['title' => 'a-legacy']);
        $other = Tenancy::runFor($this->b, fn () => LegacyPost::query()->create(['title' => 'b-legacy']));
        $rules = ['id' => [Rule::existsInTenant(LegacyPost::class)]];

        expect(passes(['id' => $own->id], $rules))->toBeTrue()
            ->and(passes(['id' => $other->id], $rules))->toBeFalse();
    });

    it('refuses a model that does not belong to a tenant', function (): void {
        Rule::existsInTenant(User::class, 'id');
    })->throws(TenancyException::class, 'does not use BelongsToTenant');

    it('binds a tenant key the rule-string syntax would read as an operator', function (string $key): void {
        Tenancy::end();

        Schema::table('posts', function (Blueprint $blueprint): void {
            $blueprint->dropForeign(['tenant_id']);
            $blueprint->string('tenant_id')->change();
        });

        DB::table('posts')->insert(['tenant_id' => $key, 'title' => 'own-row']);

        $tenant = new StringTenant;
        $tenant->setAttribute($tenant->getKeyName(), $key);
        Tenancy::initialize($tenant);

        $exists = ['title' => [Rule::existsInTenant(Post::class)]];
        $unique = ['title' => [Rule::uniqueInTenant(Post::class)]];

        expect(passes(['title' => 'own-row'], $exists))->toBeTrue()
            ->and(passes(['title' => 'a-row'], $exists))->toBeFalse()
            ->and(passes(['title' => 'b-row'], $exists))->toBeFalse()
            ->and(passes(['title' => 'a-row'], $unique))->toBeTrue();
    })->with(['NOT_NULL', 'NULL', '!x', '!1']);
});

describe('the string form', function (): void {
    it('throws when the rule is cast to a string', function (): void {
        Validator::make(['post_id' => 1], ['post_id' => (string) Rule::existsInTenant(Post::class, 'id')]);
    })->throws(TenancyException::class, "can't be written as a rule string");

    it('throws when the rule is concatenated into a rule string', function (): void {
        Validator::make(['title' => 'x'], ['title' => 'required|'.Rule::uniqueInTenant(Post::class)]);
    })->throws(TenancyException::class, 'Rule::uniqueInTenant(...)');

    it('keeps the constraint through Rule::when()', function (): void {
        $rules = ['post_id' => [Rule::when(condition: true, rules: [Rule::existsInTenant(Post::class, 'id')])]];

        expect(passes(['post_id' => $this->bPost->id], $rules))->toBeFalse()
            ->and(passes(['post_id' => $this->aPost->id], $rules))->toBeTrue();
    });

    it('keeps the constraint through Rule::forEach()', function (): void {
        $rules = ['post_ids.*' => Rule::forEach(fn (): array => [Rule::existsInTenant(Post::class, 'id')])];

        expect(passes(['post_ids' => [$this->aPost->id]], $rules))->toBeTrue()
            ->and(passes(['post_ids' => [$this->aPost->id, $this->bPost->id]], $rules))->toBeFalse();
    });

    it('keeps the constraint through Rule::anyOf()', function (): void {
        $rules = ['post_id' => [Rule::anyOf([[Rule::existsInTenant(Post::class, 'id')], ['string', 'size:3']])]];

        expect(passes(['post_id' => $this->aPost->id], $rules))->toBeTrue()
            ->and(passes(['post_id' => $this->bPost->id], $rules))->toBeFalse();
    });

    it('works in a validator built from a mix of strings and objects', function (): void {
        $validator = Validator::make(['post_id' => $this->bPost->id], ['post_id' => ['required', 'integer', Rule::existsInTenant(Post::class, 'id')]]);

        expect($validator->fails())->toBeTrue()
            ->and($validator->errors()->first('post_id'))->toBe('The selected post id is invalid.');
    });
});
