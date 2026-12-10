<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use UbayedTanvir\LaravelTenancy\Support\TenantIncarnations;

#[Signature(signature: 'tenancy:flush')]
#[Description(description: 'Forget cached tenant lookups and every `Cache::tenant()` value')]
final class FlushCommand extends Command
{
    public function handle(TenantIncarnations $tenantIncarnations): int
    {
        $tenantIncarnations->refresh();

        $this->components->info('Tenant caches flushed.');

        return self::SUCCESS;
    }
}
