<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Database;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Database\Schema\ForeignKeyDefinition;
use Illuminate\Support\Str;

/**
 * Blueprint macros for tenant columns.
 *
 * @mixin Blueprint
 */
final class SchemaBlueprintMixin
{
    /**
     * Add a tenant column with an index and a cascading foreign key.
     */
    public function tenant(): Closure
    {
        return function (?string $column = null): ColumnDefinition {
            /** @var Blueprint $this */
            $column ??= TenantColumn::foreignKey();
            $columnDefinition = TenantColumn::add($this, $column)->index();

            $this->foreign($column)
                ->references(TenantColumn::parentKey())
                ->on(TenantColumn::table())
                ->cascadeOnDelete();

            return $columnDefinition;
        };
    }

    /**
     * Add a bare tenant column with no index and no foreign key constraint.
     */
    public function tenantKey(): Closure
    {
        return function (?string $column = null): ColumnDefinition {
            /** @var Blueprint $this */
            return TenantColumn::add($this, $column);
        };
    }

    /**
     * Drop the tenant column together with its index and foreign key.
     */
    public function dropTenant(): Closure
    {
        return function (?string $column = null): void {
            /** @var Blueprint $this */
            $column ??= TenantColumn::foreignKey();

            $this->dropForeign([$column]);

            // SQLite can't drop an indexed column. A table made before
            // tenant() added the index doesn't have it.
            $index = $this->createIndexName('index', [$column]);

            if ($this->connection->getSchemaBuilder()->hasIndex($this->getTable(), $index)) {
                $this->dropIndex($index);
            }

            $this->dropColumn($column);
        };
    }

    /**
     * Add a foreign key that only accepts a row of the same tenant.
     *
     * The key covers the tenant column and the given column, so the parent
     * table needs a unique index on its tenant column and key.
     */
    public function tenantForeign(): Closure
    {
        return function (string $column, ?string $table = null, string $references = 'id', ?string $tenantColumn = null): ForeignKeyDefinition {
            /** @var Blueprint $this */
            $tenantColumn ??= TenantColumn::foreignKey();

            return $this->foreign([$tenantColumn, $column])
                ->references([$tenantColumn, $references])
                ->on($table ?? Str::plural(Str::beforeLast($column, '_'.$references)));
        };
    }

    /**
     * Drop a foreign key added by tenantForeign().
     */
    public function dropTenantForeign(): Closure
    {
        return function (string $column, ?string $tenantColumn = null): void {
            /** @var Blueprint $this */
            $this->dropForeign([$tenantColumn ?? TenantColumn::foreignKey(), $column]);
        };
    }

    /**
     * Add a nullable current-tenant column with a nullOnDelete foreign key.
     */
    public function currentTenant(): Closure
    {
        return function (?string $column = null): ColumnDefinition {
            /** @var Blueprint $this */
            $column ??= 'current_tenant_id';

            $columnDefinition = TenantColumn::add($this, $column)->nullable();

            $this->foreign($column)
                ->references(TenantColumn::parentKey())
                ->on(TenantColumn::table())
                ->nullOnDelete();

            return $columnDefinition;
        };
    }

    /**
     * Drop the current-tenant column together with its foreign key.
     */
    public function dropCurrentTenant(): Closure
    {
        return function (?string $column = null): void {
            /** @var Blueprint $this */
            $this->dropConstrainedForeignId($column ?? 'current_tenant_id');
        };
    }
}
