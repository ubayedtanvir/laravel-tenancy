<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Support;

use Illuminate\Queue\Connectors\SyncConnector;

/**
 * @internal
 */
final class TenantSyncConnector extends SyncConnector
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function connect(array $config): TenantSyncQueue
    {
        return new TenantSyncQueue(($config['after_commit'] ?? false) === true);
    }
}
