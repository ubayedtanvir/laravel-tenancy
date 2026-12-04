<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Support;

use Illuminate\Support\Defer\DeferredCallback;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use UbayedTanvir\LaravelTenancy\TenancyManager;

/**
 * Binds each defer() callback to the tenant context it was registered in.
 *
 * Laravel may flush deferred callbacks at any time (Artisan::call() inside
 * runFor() does), so they are bound when added, not when a context ends.
 *
 * @internal
 */
final class TenantDeferredCallbacks extends DeferredCallbackCollection
{
    /**
     * Take over the callbacks of the collection being replaced.
     */
    public static function from(DeferredCallbackCollection $deferredCallbackCollection): self
    {
        $collection = new self;
        $collection->callbacks = $deferredCallbackCollection->callbacks;

        return $collection;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($value instanceof DeferredCallback && \is_callable($value->callback)) {
            $value->callback = resolve(TenancyManager::class)->bind($value->callback);
        }

        parent::offsetSet($offset, $value);
    }
}
