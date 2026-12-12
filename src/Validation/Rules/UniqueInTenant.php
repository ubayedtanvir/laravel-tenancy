<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Validation\Rules;

use Illuminate\Contracts\Validation\ParameterizedRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rules\Unique;

/**
 * The unique rule, limited to the current tenant's rows.
 */
final class UniqueInTenant extends Unique implements ParameterizedRule
{
    use ChecksTenant;

    public const string MACRO = 'uniqueInTenant';

    /**
     * @param  class-string<Model>|string  $table
     */
    public function __construct(string $table, string $column = 'NULL')
    {
        $this->checkTenantOf($table);

        parent::__construct($table, $column);
    }

    /**
     * Get the extra conditions for the presence verifier.
     *
     * @return array<array-key, mixed>
     */
    public function queryConditions(): array
    {
        $conditions = parent::queryConditions();

        // The ignored id is bound as a value too, rather than passed as a
        // rule parameter, where "[field]" would be read from the input.
        if ($this->ignore !== null) {
            $ignore = $this->ignore;
            $conditions[] = fn (Builder $builder): Builder => $builder->where($this->idColumn, '!=', $ignore);
        }

        return $this->withTenantCondition($conditions);
    }

    /**
     * @return list<string>
     */
    public function toArray(): array
    {
        return ['unique', $this->table, $this->column];
    }
}
