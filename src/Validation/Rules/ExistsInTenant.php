<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Validation\Rules;

use Illuminate\Contracts\Validation\ParameterizedRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Exists;

/**
 * The exists rule, limited to the current tenant's rows.
 */
final class ExistsInTenant extends Exists implements ParameterizedRule
{
    use ChecksTenant;

    public const string MACRO = 'existsInTenant';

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
        return $this->withTenantCondition(parent::queryConditions());
    }

    /**
     * @return list<string>
     */
    public function toArray(): array
    {
        return ['exists', $this->table, $this->column];
    }
}
