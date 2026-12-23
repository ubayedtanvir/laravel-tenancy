<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use UbayedTanvir\LaravelTenancy\Support\TenantSwitch;
use UbayedTanvir\LaravelTenancy\TenancyManager;

/**
 * Redirect to a confirmation screen until the session has confirmed the
 * request tenant with Tenancy::confirmSwitch().
 *
 * A session starts confirmed for the user's landing preference as it was
 * when the session first reached a tenant route, so visiting another tenant
 * (which tenant.record saves as the new preference) doesn't confirm it.
 *
 * This middleware adds deliberate friction before a context switch and is
 * appropriate only when tenants represent hard security or legal boundaries.
 * It is not registered by default.
 */
final readonly class RequireExplicitSwitch
{
    public function __construct(private TenancyManager $tenancyManager) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $isTenant = $this->tenancyManager->currentOrFail();

        if (! $user instanceof Model || ! method_exists($user, 'currentTenantIs')) {
            return $next($request);
        }

        $session = $request->session();

        TenantSwitch::start($session, $user);

        if (TenantSwitch::confirmed($session, $isTenant)) {
            return $next($request);
        }

        // The confirmation screen returns the user here with a GET, so send a
        // form or JSON request back to its page, as redirect()->guest() does.
        $session->put('tenancy.intended', $request->isMethod('GET') && ! $request->expectsJson()
            ? $request->fullUrl()
            : url()->previous());

        $route = config('tenancy.switch_confirmation_route', 'tenant.switch.confirm');
        $parameter = config('tenancy.route_parameter', 'tenant');

        return to_route(\is_string($route) ? $route : 'tenant.switch.confirm', [
            (\is_string($parameter) ? $parameter : 'tenant') => $this->tenancyManager->routeKeyFor($isTenant),
        ]);
    }
}
