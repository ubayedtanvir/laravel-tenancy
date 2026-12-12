<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Support;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Model;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;

/**
 * The tenant a session has confirmed working in, for tenant.strict-switch.
 *
 * @internal
 */
final class TenantSwitch
{
    public const string SESSION_KEY = 'tenancy.confirmed_tenant';

    /**
     * Confirm the session works in the given tenant.
     */
    public static function confirm(Session $session, IsTenant $isTenant): void
    {
        $session->put(self::SESSION_KEY, (string) $isTenant->getKey());
    }

    /**
     * Determine whether the session has confirmed the given tenant.
     */
    public static function confirmed(Session $session, IsTenant $isTenant): bool
    {
        return $session->get(self::SESSION_KEY) === (string) $isTenant->getKey();
    }

    /**
     * Take the user's landing preference as the session's starting tenant,
     * before anything in the session can change it.
     */
    public static function start(Session $session, Model $user): void
    {
        if ($session->exists(self::SESSION_KEY) || ! method_exists($user, 'getCurrentTenantColumn')) {
            return;
        }

        $column = $user->getCurrentTenantColumn();
        $stored = \is_string($column) ? $user->getAttribute($column) : null;

        $session->put(self::SESSION_KEY, \is_scalar($stored) ? (string) $stored : null);
    }
}
