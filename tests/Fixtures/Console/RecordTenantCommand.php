<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Console;

use Closure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use UbayedTanvir\LaravelTenancy\Concerns\InteractsWithTenants;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;

/**
 * Records the tenants it runs for, and returns the outcome set for each:
 * an exit code, or a closure given the command.
 */
#[Signature(signature: 'test:record')]
#[Description(description: 'Fixture command whose outcome differs by tenant')]
final class RecordTenantCommand extends Command
{
    use InteractsWithTenants;

    /** @var list<mixed> */
    public array $ran = [];

    /** @param array<string, int|Closure(self): int> $outcomes */
    public function __construct(private readonly array $outcomes = [])
    {
        parent::__construct();
    }

    protected function handleForTenant(IsTenant $isTenant): int
    {
        $this->ran[] = tenant_id();

        $outcome = $this->outcomes[$isTenant->getRouteKey()] ?? self::SUCCESS;

        return $outcome instanceof Closure ? $outcome($this) : $outcome;
    }
}
