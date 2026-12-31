<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * @return list<array{columns: list<string>, unique: bool}>
 */
function tenantIndexesOn(string $table, string $column = 'tenant_id'): array
{
    return collect(Schema::getIndexes($table))
        ->filter(fn (array $index): bool => $index['columns'] === [$column])
        ->map(fn (array $index): array => ['columns' => $index['columns'], 'unique' => $index['unique']])
        ->values()
        ->all();
}

it('indexes the tenant column', function (): void {
    Schema::create('invoices', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->tenant();
    });

    expect(tenantIndexesOn('invoices'))->toBe([['columns' => ['tenant_id'], 'unique' => false]])
        ->and(Schema::getForeignKeys('invoices'))->toHaveCount(1);
});

it('indexes a custom and nullable tenant column', function (): void {
    Schema::create('invoices', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->tenant('account_id')->nullable();
    });

    expect(tenantIndexesOn('invoices', 'account_id'))->toHaveCount(1)
        ->and(collect(Schema::getColumns('invoices'))->firstWhere('name', 'account_id')['nullable'])->toBeTrue();
});

it('indexes a tenant column added to an existing table', function (): void {
    Schema::create('invoices', function (Blueprint $blueprint): void {
        $blueprint->id();
    });

    Schema::table('invoices', function (Blueprint $blueprint): void {
        $blueprint->tenant()->nullable();
    });

    expect(tenantIndexesOn('invoices'))->toHaveCount(1);
});

it('adds one index when index() is chained as well', function (): void {
    Schema::create('invoices', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->tenant()->index();
    });

    expect(tenantIndexesOn('invoices'))->toBe([['columns' => ['tenant_id'], 'unique' => false]]);
});

it('adds only the unique index when unique() is chained', function (): void {
    Schema::create('settings', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->tenant()->unique();
    });

    expect(tenantIndexesOn('settings'))->toBe([['columns' => ['tenant_id'], 'unique' => true]]);
});

it('allows composite indexes that start with the tenant column', function (): void {
    Schema::create('invoices', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->tenant();
        $blueprint->string('number');
        $blueprint->unique(['tenant_id', 'number']);
        $blueprint->index(['tenant_id', 'id']);
    });

    expect(tenantIndexesOn('invoices'))->toHaveCount(1)
        ->and(Schema::hasIndex('invoices', ['tenant_id', 'number'], 'unique'))->toBeTrue()
        ->and(Schema::hasIndex('invoices', ['tenant_id', 'id']))->toBeTrue();
});

it('leaves tenantKey() without an index', function (): void {
    Schema::create('invoices', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->tenantKey();
    });

    expect(tenantIndexesOn('invoices'))->toBe([]);
});

it('drops the tenant column and can add it again', function (?string $column): void {
    Schema::create('invoices', function (Blueprint $blueprint) use ($column): void {
        $blueprint->id();
        $blueprint->tenant($column);
    });

    Schema::table('invoices', function (Blueprint $blueprint) use ($column): void {
        $blueprint->dropTenant($column);
    });

    expect(Schema::getColumnListing('invoices'))->toBe(['id'])
        ->and(Schema::getForeignKeys('invoices'))->toBe([]);

    Schema::table('invoices', function (Blueprint $blueprint) use ($column): void {
        $blueprint->tenant($column)->nullable();
    });

    expect(tenantIndexesOn('invoices', $column ?? 'tenant_id'))->toHaveCount(1);
})->with([
    'configured column' => [null],
    'custom column' => ['account_id'],
]);

it('drops the tenant column of a table made without the index', function (): void {
    Schema::create('invoices', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->tenantKey();
        $blueprint->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
    });

    Schema::table('invoices', function (Blueprint $blueprint): void {
        $blueprint->dropTenant();
    });

    expect(Schema::getColumnListing('invoices'))->toBe(['id']);
});

it('drops the tenant column when the connection has a table prefix', function (bool $prefixIndexes): void {
    $default = config('database.default');

    config(['database.connections.prefixed' => [
        ...config('database.connections.'.$default),
        'prefix' => 'app_',
        'prefix_indexes' => $prefixIndexes,
    ]]);
    config(['database.default' => 'prefixed']);

    Schema::dropIfExists('invoices');
    Schema::dropIfExists('tenants');
    Schema::create('tenants', function (Blueprint $blueprint): void {
        $blueprint->id();
    });
    Schema::create('invoices', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->tenant();
    });

    expect(tenantIndexesOn('invoices'))->toHaveCount(1);

    Schema::table('invoices', function (Blueprint $blueprint): void {
        $blueprint->dropTenant();
    });

    expect(Schema::getColumnListing('invoices'))->toBe(['id']);

    Schema::drop('invoices');
    Schema::drop('tenants');
    DB::purge('prefixed');

    // Rolling the migrations back uses the default connection.
    config(['database.default' => $default]);
})->with(['prefixed index names' => true, 'plain index names' => false]);
