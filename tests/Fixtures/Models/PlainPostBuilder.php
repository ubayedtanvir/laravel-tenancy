<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Builder;

/**
 * An ordinary app builder: tenancy must keep working without changes to it.
 *
 * @extends Builder<CustomBuilderPost>
 */
final class PlainPostBuilder extends Builder
{
    /**
     * @return $this
     */
    public function titled(string $title): self
    {
        return $this->where('title', $title);
    }
}
