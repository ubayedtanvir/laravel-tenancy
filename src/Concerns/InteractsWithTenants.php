<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Concerns;

use Illuminate\Console\ManuallyFailedException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\LazyCollection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Throwable;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;
use UbayedTanvir\LaravelTenancy\Contracts\TenantRepository;
use UbayedTanvir\LaravelTenancy\TenancyManager;

/**
 * Adds --tenant=* and --all to a console command and runs handleForTenant() in
 * each tenant's context.
 *
 * The command stops at the first tenant that fails, unless it is given
 * --continue-on-error. Either way it exits with the last failure's code.
 *
 * @mixin Command
 */
trait InteractsWithTenants
{
    protected function configure(): void
    {
        parent::configure();

        $this->addOption('tenant', null, InputOption::VALUE_IS_ARRAY | InputOption::VALUE_REQUIRED, 'One or more tenant route keys');
        $this->addOption('all', null, InputOption::VALUE_NONE, 'Run for every tenant');
        $this->addOption('continue-on-error', null, InputOption::VALUE_NONE, 'Keep going if a tenant fails');
    }

    public function handle(): int
    {
        if (! $this->option('all') && $this->tenantKeys() === []) {
            $this->components->error('Choose the tenants to run for with --tenant or --all.');

            return Command::INVALID;
        }

        $status = Command::SUCCESS;

        foreach ($this->selectedTenants() as $key => $tenant) {
            if ($tenant === null) {
                $this->components->error(\sprintf('Tenant [%s] was not found.', $key));
                $code = Command::FAILURE;
            } else {
                $code = $this->attemptForTenant($tenant);
            }

            if ($code === Command::SUCCESS) {
                continue;
            }

            $status = $code;

            if (! $this->option('continue-on-error')) {
                break;
            }
        }

        return $status;
    }

    private function attemptForTenant(IsTenant $isTenant): int
    {
        $tenancyManager = resolve(TenancyManager::class);

        try {
            return $tenancyManager->runFor($isTenant, fn (): int => $this->handleForTenant($isTenant));
        } catch (Throwable $throwable) {
            throw_unless($this->option('continue-on-error'), $throwable);

            // $this->fail() is a result, not an error to report.
            report_unless($throwable instanceof ManuallyFailedException, $throwable);

            $this->components->error(\sprintf('Tenant [%s] failed: %s', $tenancyManager->routeKeyFor($isTenant), $throwable->getMessage()));

            return Command::FAILURE;
        }
    }

    /**
     * The chosen tenants, loaded as the command reaches them. With --tenant,
     * they are keyed by route key, and null when there is no such tenant.
     *
     * @return iterable<int|string, IsTenant|null>
     */
    private function selectedTenants(): iterable
    {
        if ($this->option('all')) {
            /** @var LazyCollection<int, Model&IsTenant> $tenants */
            $tenants = resolve(TenancyManager::class)->tenantModel()->newQuery()->lazyById(100);

            return $tenants;
        }

        $tenantRepository = resolve(TenantRepository::class);

        return LazyCollection::make($this->tenantKeys())
            ->mapWithKeys(fn (string $key): array => [$key => $tenantRepository->findByRouteKey($key)]);
    }

    /**
     * @return list<string>
     */
    private function tenantKeys(): array
    {
        $keys = $this->option('tenant');

        if (! \is_array($keys)) {
            return [];
        }

        return array_values(array_filter($keys, \is_string(...)));
    }

    abstract protected function handleForTenant(IsTenant $isTenant): int;
}
