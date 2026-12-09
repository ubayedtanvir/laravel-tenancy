<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;
use UbayedTanvir\LaravelTenancy\Contracts\TenantResolver;
use UbayedTanvir\LaravelTenancy\Events\TenantResolutionFailed;
use UbayedTanvir\LaravelTenancy\Exceptions\TenancyException;
use UbayedTanvir\LaravelTenancy\Resolvers\ChainTenantResolver;
use UbayedTanvir\LaravelTenancy\Resolvers\HeaderTenantResolver;
use UbayedTanvir\LaravelTenancy\Support\TerminatingCallbacks;
use UbayedTanvir\LaravelTenancy\TenancyManager;

/**
 * Resolve the current tenant from the request and bind it to the manager.
 */
final readonly class IdentifyTenant
{
    private const string TERMINATING = 'tenancy.terminating';

    public function __construct(
        private TenantResolver $tenantResolver,
        private TenancyManager $tenancyManager,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        throw_if(
            ! app()->isProduction() && $this->bindingsAlreadySubstituted($request),
            TenancyException::class,
            'IdentifyTenant ran after SubstituteBindings, so route-model binding for '.
            'tenant-scoped models resolves without a tenant. Register IdentifyTenant '.
            'before SubstituteBindings in your middleware priority (bootstrap/app.php).'
        );

        $parameter = $this->routeParameter();

        // A cleanup skipped on a long-lived worker must not leak into this request.
        if (\array_key_exists($parameter, URL::getDefaultParameters())) {
            URL::defaults([$parameter => null]);
        }

        $custom = $this->tenancyManager->customResolver();

        $tenant = $custom instanceof Closure
            ? $custom($request)
            : $this->tenantResolver->resolve($request);

        if ($tenant === null) {
            event(new TenantResolutionFailed($request));

            return $this->varyOnTenantHeader($next($request), $custom);
        }

        $request->attributes->set(self::TERMINATING, [$tenant, TerminatingCallbacks::count()]);

        $this->tenancyManager->initialize($tenant);

        $route = $request->route();

        if ($route instanceof Route && $route->hasParameter($parameter)) {
            $route->setParameter($parameter, $tenant);
        }

        URL::defaults([$parameter => $this->tenancyManager->routeKeyFor($tenant)]);

        return $this->varyOnTenantHeader($next($request), $custom);
    }

    /**
     * Post-response work registered during the request (terminating callbacks,
     * after-response dispatches) runs after this, so it is bound to the
     * request's tenant before the tenant and its URL default are cleared.
     */
    public function terminate(Request $request): void
    {
        $terminating = $request->attributes->get(self::TERMINATING);

        if (\is_array($terminating)
            && ($terminating[0] ?? null) instanceof IsTenant
            && \is_int($terminating[1] ?? null)
        ) {
            TerminatingCallbacks::bindSince($terminating[1], $terminating[0]);
        }

        $this->tenancyManager->end();
    }

    /**
     * When the tenant header can choose the tenant, the response depends on
     * it, so a shared cache must key on it too. Path-only resolution adds
     * nothing; a custom resolver must set its own Vary.
     */
    private function varyOnTenantHeader(Response $response, ?Closure $custom): Response
    {
        if ($custom instanceof Closure || ! $this->readsTenantHeader()) {
            return $response;
        }

        $header = config('tenancy.header', 'X-Tenant');
        $header = \is_string($header) ? $header : 'X-Tenant';

        $vary = array_values(array_filter($response->getVary(), \is_string(...)));
        $lowercase = array_map(strtolower(...), $vary);

        if (\in_array('*', $vary, strict: true) || \in_array(strtolower($header), $lowercase, strict: true)) {
            return $response;
        }

        // One header line: HandlePrecognitiveRequests rebuilds Vary from the
        // first line only, and would drop the tenant header from a second.
        $response->setVary(implode(', ', [...$vary, $header]));

        return $response;
    }

    private function readsTenantHeader(): bool
    {
        return $this->tenantResolver instanceof HeaderTenantResolver
            || ($this->tenantResolver instanceof ChainTenantResolver
                && $this->tenantResolver->contains(HeaderTenantResolver::class));
    }

    private function routeParameter(): string
    {
        $parameter = config('tenancy.route_parameter', 'tenant');

        return \is_string($parameter) ? $parameter : 'tenant';
    }

    private function bindingsAlreadySubstituted(Request $request): bool
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            return false;
        }

        foreach ($route->parameters() as $parameter) {
            if ($parameter instanceof Model
                && \in_array(BelongsToTenant::class, class_uses_recursive($parameter), strict: true)) {
                return true;
            }
        }

        return false;
    }
}
