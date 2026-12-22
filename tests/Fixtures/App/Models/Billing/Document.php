<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;

/**
 * Abstract tenant-scoped base model, with no table of its own.
 */
abstract class Document extends Model
{
    use BelongsToTenant;
}
