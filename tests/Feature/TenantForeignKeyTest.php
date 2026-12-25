<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * SQLite can't turn foreign keys on inside the RefreshDatabase transaction,
 * so there these tables live on a connection of their own that enforces them.
 */
beforeEach(function (): void {
    if (DB::getDriverName() === 'sqlite') {
        config(['database.connections.constrained' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'foreign_key_constraints' => true,
        ]]);
        config(['database.default' => 'constrained']);
    }

    Schema::create('projects', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->tenantKey();
        $blueprint->unique(['tenant_id', 'id']);
    });

    Schema::create('tasks', function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->tenantKey();
        $blueprint->foreignId('project_id')->nullable();
        $blueprint->tenantForeign('project_id')->cascadeOnDelete();
    });

    $this->a = 1;
    $this->aProject = DB::table('projects')->insertGetId(['tenant_id' => 1]);
    $this->bProject = DB::table('projects')->insertGetId(['tenant_id' => 2]);
});

it('accepts a reference to a row of the same tenant', function (): void {
    DB::table('tasks')->insert(['tenant_id' => $this->a, 'project_id' => $this->aProject]);

    expect(DB::table('tasks')->count())->toBe(1);
});

it("refuses a reference to another tenant's row at the database", function (): void {
    expect(fn () => DB::table('tasks')->insert(['tenant_id' => $this->a, 'project_id' => $this->bProject]))
        ->toThrow(QueryException::class);

    // PostgreSQL accepts no more queries in a transaction after an error.
    DB::rollBack();
});

it('allows a null reference', function (): void {
    DB::table('tasks')->insert(['tenant_id' => $this->a, 'project_id' => null]);

    expect(DB::table('tasks')->count())->toBe(1);
});

it('covers the tenant column and guesses the table as constrained() does', function (): void {
    $foreignKey = collect(Schema::getForeignKeys('tasks'))->firstWhere('foreign_table', 'projects');

    expect($foreignKey['columns'])->toBe(['tenant_id', 'project_id'])
        ->and($foreignKey['foreign_columns'])->toBe(['tenant_id', 'id'])
        ->and($foreignKey['on_delete'])->toBe('cascade');
});

it('takes the table, referenced column and tenant column', function (): void {
    Schema::create('owners', function (Blueprint $blueprint): void {
        $blueprint->foreignId('account_id');
        $blueprint->string('code');
        $blueprint->unique(['account_id', 'code']);
    });

    Schema::create('items', function (Blueprint $blueprint): void {
        $blueprint->foreignId('account_id');
        $blueprint->string('owner_code');
        $blueprint->tenantForeign('owner_code', 'owners', 'code', 'account_id');
    });

    $foreignKey = Schema::getForeignKeys('items')[0];

    expect($foreignKey['foreign_table'])->toBe('owners')
        ->and($foreignKey['columns'])->toBe(['account_id', 'owner_code'])
        ->and($foreignKey['foreign_columns'])->toBe(['account_id', 'code']);
});

it('drops the key with dropTenantForeign()', function (): void {
    Schema::table('tasks', function (Blueprint $blueprint): void {
        $blueprint->dropTenantForeign('project_id');
    });

    expect(collect(Schema::getForeignKeys('tasks'))->firstWhere('foreign_table', 'projects'))->toBeNull();

    DB::table('tasks')->insert(['tenant_id' => $this->a, 'project_id' => $this->bProject]);

    expect(DB::table('tasks')->count())->toBe(1);
});
