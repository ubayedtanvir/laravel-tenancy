<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\MorphPivot;
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;

/**
 * Composite-keyed polymorphic tenant pivot.
 */
final class Taggable extends MorphPivot
{
    use BelongsToTenant;

    protected $table = 'taggables';
}
