<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Database;

use Illuminate\Database\Eloquent\Relations\Pivot;
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;

/**
 * Default pivot model for belongsToManyInTenant() relations that do not name one.
 * Extend it, or use BelongsToTenant on your own pivot, to customise.
 */
class TenantPivot extends Pivot
{
    use BelongsToTenant;
}
