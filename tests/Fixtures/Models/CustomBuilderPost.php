<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;

/**
 * A tenant-scoped model with an ordinary custom Eloquent builder.
 */
#[UseEloquentBuilder(builderClass: PlainPostBuilder::class)]
final class CustomBuilderPost extends Model
{
    use BelongsToTenant;

    protected $table = 'posts';

    protected $guarded = [];
}
