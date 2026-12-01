<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;

/**
 * A second scoped model sharing the tenant_id column name with Post, used to
 * prove the scope qualifies its column and joins do not raise "ambiguous
 * column tenant_id".
 */
final class Comment extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    /**
     * @return BelongsTo<Post, $this>
     */
    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }
}
