<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Database\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use UbayedTanvir\LaravelTenancy\Database\TenantMorphPivot;

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 * @template TPivotModel of Pivot = TenantMorphPivot
 * @template TAccessor of string = 'pivot'
 *
 * @extends MorphToMany<TRelatedModel, TDeclaringModel, TPivotModel, TAccessor>
 */
final class TenantMorphToMany extends MorphToMany
{
    use InteractsWithTenantPivot;

    /**
     * Use a custom pivot model. It must use BelongsToTenant.
     *
     * @template TNewPivotModel of Pivot
     *
     * @param  class-string<TNewPivotModel>  $class
     * @return $this
     *
     * @phpstan-this-out static<TRelatedModel, TDeclaringModel, TNewPivotModel, TAccessor>
     */
    public function using($class) // @pest-ignore-type
    {
        parent::using($class);

        return $this->scopeToTenantPivot();
    }

    /**
     * @return class-string<Pivot>
     */
    protected function defaultTenantPivot(): string
    {
        return TenantMorphPivot::class;
    }
}
