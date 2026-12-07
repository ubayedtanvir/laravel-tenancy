<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Support;

use Illuminate\Queue\Connectors\BackgroundConnector;

/**
 * @internal
 */
final class TenantBackgroundConnector extends BackgroundConnector
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function connect(array $config): TenantBackgroundQueue
    {
        return new TenantBackgroundQueue(($config['after_commit'] ?? false) === true);
    }
}
