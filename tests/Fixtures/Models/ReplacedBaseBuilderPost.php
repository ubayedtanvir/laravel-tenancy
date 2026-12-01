<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;

/**
 * A tenant-scoped model that replaces the base query builder, which the
 * package must refuse rather than run unprotected.
 */
final class ReplacedBaseBuilderPost extends Model
{
    use BelongsToTenant;

    protected $table = 'posts';

    protected $guarded = [];

    protected function newBaseQueryBuilder(): Builder
    {
        return $this->getConnection()->query();
    }
}
