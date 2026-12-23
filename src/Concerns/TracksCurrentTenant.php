<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;
use UbayedTanvir\LaravelTenancy\Contracts\TenantMembership;
use UbayedTanvir\LaravelTenancy\Support\TenantIdentity;

/**
 * Tracks the user's last-active tenant as a landing preference.
 *
 * This is a UI convenience, not an authorization input. The current URL remains
 * authoritative for tenant scoping; this column only answers where to redirect
 * a user who arrives without naming a tenant.
 *
 * @mixin Model
 */
trait TracksCurrentTenant
{
    /**
     * Guard the current tenant column against mass assignment.
     */
    public function initializeTracksCurrentTenant(): void
    {
        // Laravel reads #[Guarded] and #[Unguarded] only while the model has
        // its default guards, so read them before adding the column.
        $this->initializeGuardsAttributes();

        // Laravel also accepts `$guarded = false`.
        $this->guarded = \is_array($this->guarded) ? $this->guarded : [];

        // ['*'] already guards the column. Adding to it would leave every
        // other column mass assignable.
        if (! \in_array('*', $this->guarded, strict: true)) {
            $this->mergeGuarded([$this->getCurrentTenantColumn()]);
        }
    }

    public function getCurrentTenantColumn(): string
    {
        if (property_exists($this, 'currentTenantColumn')
            && \is_string($this->currentTenantColumn)
            && $this->currentTenantColumn !== ''
        ) {
            return $this->currentTenantColumn;
        }

        return 'current_tenant_id';
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function currentTenant(): BelongsTo
    {
        /** @var class-string<Model> $model */
        $model = config('tenancy.tenant.model');

        return $this->belongsTo($model, $this->getCurrentTenantColumn());
    }

    public function currentTenantIs(IsTenant $isTenant): bool
    {
        $stored = $this->getAttribute($this->getCurrentTenantColumn());

        return \is_scalar($stored) && (string) $stored === (string) $isTenant->getKey();
    }

    /**
     * Record a tenant as this user's landing preference.
     *
     * Uses saveQuietly to avoid triggering model observers and broadcasts for
     * what is bookkeeping, not a domain event.
     */
    public function switchTo(IsTenant $isTenant): static
    {
        $this->forceFill([
            $this->getCurrentTenantColumn() => $isTenant->getKey(),
        ])->saveQuietly();

        return $this;
    }

    public function forgetCurrentTenant(): static
    {
        $this->forceFill([
            $this->getCurrentTenantColumn() => null,
        ])->saveQuietly();

        return $this;
    }

    public function switchToDefault(): static
    {
        $fallback = $this->defaultLandingTenant();

        if ($fallback !== null) {
            $this->switchTo($fallback);
        } else {
            $this->forgetCurrentTenant();
        }

        return $this;
    }

    /**
     * Resolve the user's landing tenant, healing a stale preference if necessary.
     *
     * Returns null only when the user has no accessible tenant.
     */
    public function resolveLandingTenant(): ?IsTenant
    {
        $tenant = $this->currentTenant()->first();

        if ($tenant instanceof IsTenant && $this->canAccessTenant($tenant)) {
            return $tenant;
        }

        $fallback = $this->defaultLandingTenant();

        if ($fallback !== null) {
            $this->switchTo($fallback);
        } elseif ($tenant !== null) {
            $this->forgetCurrentTenant();
        }

        return $fallback;
    }

    /**
     * Override this method to provide a default landing tenant.
     */
    protected function defaultLandingTenant(): ?IsTenant
    {
        if (method_exists($this, 'tenants')) {
            $tenant = $this->tenants()->first();

            return $tenant instanceof IsTenant ? $tenant : null;
        }

        throw new \LogicException('No default landing tenant provided.');
    }

    private function canAccessTenant(IsTenant $isTenant): bool
    {
        // The tenant IS the user in single-user-per-tenant applications.
        if ($this instanceof IsTenant && TenantIdentity::same($this, $isTenant)) {
            return true;
        }

        return $this instanceof TenantMembership && $this->belongsToTenant($isTenant);
    }
}
