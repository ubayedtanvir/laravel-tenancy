<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;

/**
 * Tenant-scoped model related to itself by a code that every tenant can use.
 */
final class Category extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $guarded = [];

    /**
     * @return HasMany<self, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_code', 'code');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_code', 'code');
    }

    /**
     * @return BelongsToMany<self, $this>
     */
    public function related(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'related_categories', 'code', 'related_code', 'code', 'code');
    }

    /**
     * @return MorphMany<self, $this>
     */
    public function attached(): MorphMany
    {
        return $this->morphMany(self::class, 'attachable', 'attachable_type', 'attachable_code', 'code');
    }
}
