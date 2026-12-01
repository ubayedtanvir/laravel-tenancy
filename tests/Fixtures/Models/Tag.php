<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use UbayedTanvir\LaravelTenancy\Concerns\HasTenantRelations;

/**
 * A global model attached polymorphically per tenant.
 */
final class Tag extends Model
{
    use HasTenantRelations;

    public $timestamps = false;

    protected $guarded = [];

    /**
     * @return MorphToMany<User, $this, Taggable>
     */
    public function users(): MorphToMany
    {
        return $this->morphedByManyInTenant(User::class, 'taggable')->using(Taggable::class);
    }
}
