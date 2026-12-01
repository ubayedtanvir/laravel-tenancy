<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Arr;
use UbayedTanvir\LaravelTenancy\Database\Relations\TenantBelongsToMany;
use UbayedTanvir\LaravelTenancy\Database\Relations\TenantMorphToMany;
use UbayedTanvir\LaravelTenancy\Database\TenantMorphPivot;
use UbayedTanvir\LaravelTenancy\Database\TenantPivot;

/**
 * Many-to-many relations whose pivot rows belong to a tenant.
 *
 * Each method takes the same arguments as its Laravel counterpart and
 * only reads and writes the current tenant's pivot rows.
 *
 * @mixin Model
 */
trait HasTenantRelations
{
    /**
     * Define a many-to-many relationship scoped to the current tenant's pivot rows.
     *
     * @template TRelatedModel of Model
     *
     * @param  class-string<TRelatedModel>  $related
     * @param  class-string<Pivot>|string|null  $table
     * @return TenantBelongsToMany<TRelatedModel, $this, TenantPivot>
     */
    public function belongsToManyInTenant(
        string $related,
        ?string $table = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null,
        ?string $relation = null,
    ): TenantBelongsToMany {
        /** @var TenantBelongsToMany<TRelatedModel, $this, TenantPivot> */
        return TenantBelongsToMany::fromRelation($this->belongsToMany(
            $related, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey,
            $relation ?? $this->guessTenantRelation(),
        ));
    }

    /**
     * Define a polymorphic many-to-many relationship scoped to the current tenant's pivot rows.
     *
     * @template TRelatedModel of Model
     *
     * @param  class-string<TRelatedModel>  $related
     * @return TenantMorphToMany<TRelatedModel, $this, TenantMorphPivot>
     */
    public function morphToManyInTenant(
        string $related,
        string $name,
        ?string $table = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null,
        ?string $relation = null,
        bool $inverse = false,
    ): TenantMorphToMany {
        /** @var TenantMorphToMany<TRelatedModel, $this, TenantMorphPivot> */
        return TenantMorphToMany::fromRelation($this->morphToMany(
            $related, $name, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey,
            $relation ?? $this->guessTenantRelation(), $inverse,
        ));
    }

    /**
     * Define the inverse polymorphic many-to-many relationship scoped to the current tenant's pivot rows.
     *
     * @template TRelatedModel of Model
     *
     * @param  class-string<TRelatedModel>  $related
     * @return TenantMorphToMany<TRelatedModel, $this, TenantMorphPivot>
     */
    public function morphedByManyInTenant(
        string $related,
        string $name,
        ?string $table = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null,
        ?string $relation = null,
    ): TenantMorphToMany {
        /** @var TenantMorphToMany<TRelatedModel, $this, TenantMorphPivot> */
        return TenantMorphToMany::fromRelation($this->morphedByMany(
            $related, $name, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey,
            $relation ?? $this->guessTenantRelation(),
        ));
    }

    /**
     * The calling relation method's name, as Laravel guesses it for its own
     * many-to-many methods.
     */
    protected function guessTenantRelation(): ?string
    {
        $caller = Arr::first(
            debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),
            static fn (array $trace): bool => ! \in_array($trace['function'], [
                'belongsToManyInTenant', 'morphToManyInTenant', 'morphedByManyInTenant', 'guessTenantRelation',
            ], strict: true),
        );

        return $caller['function'] ?? null;
    }
}
