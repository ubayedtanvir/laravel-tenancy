<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Database;

use Illuminate\Database\Eloquent\Relations\MorphPivot;
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;

/**
 * Default pivot model for morphToManyInTenant() and morphedByManyInTenant()
 * relations that do not name one. Extend it, or use BelongsToTenant on your own pivot, to customise.
 */
class TenantMorphPivot extends MorphPivot
{
    use BelongsToTenant;
}
