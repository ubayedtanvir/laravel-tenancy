<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Validation\Rules;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;
use UbayedTanvir\LaravelTenancy\Database\TenantScope;
use UbayedTanvir\LaravelTenancy\Exceptions\TenancyException;
use UbayedTanvir\LaravelTenancy\TenancyManager;

/**
 * @internal
 */
trait ChecksTenant
{
    /**
     * The model class or table name the rule was given.
     */
    private string $tenantSubject;

    /**
     * The column holding each row's tenant.
     */
    private string $tenantColumn;

    private function checkTenantOf(string $table): void
    {
        $this->tenantSubject = $table;
        $this->tenantColumn = $this->tenantColumnOf($table);
    }

    private function tenantColumnOf(string $table): string
    {
        $tenancyManager = resolve(TenancyManager::class);

        if (! str_contains($table, '\\') || ! is_subclass_of($table, Model::class)) {
            return $tenancyManager->foreignKey();
        }

        throw_unless(
            \in_array(BelongsToTenant::class, class_uses_recursive($table), strict: true),
            TenancyException::class,
            \sprintf('[%s] does not use BelongsToTenant, so it has no tenant to check against.', $table),
        );

        return $tenancyManager->foreignKeyFor(new $table);
    }

    /**
     * Add the current tenant to the presence verifier's conditions.
     *
     * @param  array<array-key, mixed>  $conditions
     * @return array<array-key, mixed>
     */
    private function withTenantCondition(array $conditions): array
    {
        $tenant = TenantScope::tenantFor($this->tenantSubject);

        // Bound as a value, so a key such as "NULL" or "!x" is never read
        // as an operator.
        if ($tenant !== null) {
            $conditions[] = fn (Builder $builder): Builder => $builder->where($this->tenantColumn, '=', $tenant);
        }

        return $conditions;
    }

    /**
     * The string form would drop the tenant condition, so there isn't one.
     */
    public function __toString(): string
    {
        throw new TenancyException(\sprintf(
            "[%s] can't be written as a rule string, because the string would drop the tenant check. Pass the rule object in an array instead, such as ['required', Rule::%s(...)].",
            static::class,
            static::MACRO,
        ));
    }
}
