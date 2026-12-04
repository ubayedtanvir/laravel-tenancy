<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Support;

use Closure;
use Illuminate\Foundation\Application;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;
use UbayedTanvir\LaravelTenancy\TenancyManager;

/**
 * Binds application terminating callbacks to the tenant context they were
 * registered in. Laravel offers no hook when one is registered, so callbacks
 * added since a known count are wrapped when that context ends. This is safe
 * because terminating callbacks only run when the application terminates.
 *
 * @internal
 */
final class TerminatingCallbacks
{
    public static function count(): int
    {
        $application = app();

        if (! $application instanceof Application) {
            return 0;
        }

        return Closure::bind(
            fn (): int => \count($this->terminatingCallbacks),
            $application,
            Application::class,
        )();
    }

    /**
     * Run every callback registered after the given count in the given
     * tenant context (or with no tenant).
     */
    public static function bindSince(int $count, ?IsTenant $isTenant): void
    {
        $application = app();

        if (! $application instanceof Application) {
            return;
        }

        $bind = static fn (callable|string $callback): Closure => static fn (): mixed => resolve(TenancyManager::class)
            ->runWithin($isTenant, static fn (): mixed => app()->call($callback));

        Closure::bind(
            function () use ($count, $bind): void {
                foreach (\array_slice($this->terminatingCallbacks, $count, preserve_keys: true) as $index => $callback) {
                    $this->terminatingCallbacks[$index] = $bind($callback);
                }
            },
            $application,
            Application::class,
        )();
    }
}
