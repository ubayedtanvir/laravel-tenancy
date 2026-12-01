<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * An app-defined relation subclass that tenant pivot relations must refuse.
 *
 * @extends BelongsToMany<Role, User>
 */
final class CustomBelongsToMany extends BelongsToMany {}
