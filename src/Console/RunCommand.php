<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\StringInput;
use UbayedTanvir\LaravelTenancy\Concerns\InteractsWithTenants;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;
use UbayedTanvir\LaravelTenancy\TenancyManager;

#[Signature(signature: 'tenancy:run {task : The artisan command, quoted together with its arguments and options}')]
#[Description(description: "Run an artisan command in each tenant's context")]
final class RunCommand extends Command
{
    use InteractsWithTenants;

    protected function handleForTenant(IsTenant $isTenant): int
    {
        /** @var string $task */
        $task = $this->argument('task');

        $this->components->info(\sprintf('Running [%s] for tenant [%s]', $task, resolve(TenancyManager::class)->routeKeyFor($isTenant)));

        // call() takes the arguments as an array, so do what it does with a
        // string: pass on options such as --quiet, and restore the prompts.
        $input = new StringInput(implode(' ', [...array_keys($this->context()), $task]));
        $input->setInteractive(! $input->hasParameterOption(['--no-interaction', '-n'], onlyParams: true));

        try {
            return $this->resolveCommand((string) $input->getFirstArgument())->run($input, $this->output);
        } finally {
            $this->restorePrompts();
        }
    }
}
