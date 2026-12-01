<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;

/**
 * A tenant-scoped model whose own global scope adds a raw OR, the order
 * the tenant scope must still constrain.
 */
final class RawScopedPost extends Model
{
    use BelongsToTenant;

    protected $table = 'posts';

    protected $guarded = [];

    protected static function booted(): void
    {
        self::addGlobalScope('raw-or', fn (Builder $query) => $query->whereRaw("title = 'nope' OR title = 'b-dummy'"));
    }
}
