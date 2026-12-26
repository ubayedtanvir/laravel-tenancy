<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Console\RecordTenantCommand;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;

beforeEach(function (): void {
    $this->a = Tenant::query()->create(['slug' => 'a']);
    $this->b = Tenant::query()->create(['slug' => 'b']);
    $this->c = Tenant::query()->create(['slug' => 'c']);

    $this->ids = fn (string ...$slugs): array => array_map(fn (string $slug): mixed => $this->{$slug}->getKey(), $slugs);
});

/**
 * @param  array<string, int|Closure(Command): int>  $outcomes
 */
function recordTenants(array $outcomes = []): RecordTenantCommand
{
    resolve(Kernel::class)->registerCommand($command = new RecordTenantCommand($outcomes));

    return $command;
}

dataset('selections', [
    '--all' => [['--all' => true]],
    '--tenant' => [['--tenant' => ['a', 'b', 'c']]],
]);

describe('a command using InteractsWithTenants', function (): void {
    it('succeeds when every tenant does', function (array $options): void {
        $command = recordTenants();

        $this->artisan('test:record', $options)->assertExitCode(0);

        expect($command->ran)->toBe(($this->ids)('a', 'b', 'c'))
            ->and(tenant())->toBeNull();
    })->with('selections');

    it('stops at the first failure and exits with its code', function (array $options): void {
        $command = recordTenants(['b' => 3]);

        $this->artisan('test:record', $options)->assertExitCode(3);

        expect($command->ran)->toBe(($this->ids)('a', 'b'));
    })->with('selections');

    it('reaches every tenant with --continue-on-error and still fails', function (array $options): void {
        $command = recordTenants(['a' => 3]);

        $this->artisan('test:record', [...$options, '--continue-on-error' => true])->assertExitCode(3);

        expect($command->ran)->toBe(($this->ids)('a', 'b', 'c'));
    })->with('selections');

    it('throws the exception that stops it', function (array $options): void {
        $command = recordTenants(['b' => fn (): int => throw new RuntimeException('boom')]);

        expect(fn () => Artisan::call('test:record', $options))->toThrow(RuntimeException::class, 'boom')
            ->and($command->ran)->toBe(($this->ids)('a', 'b'))
            ->and(tenant())->toBeNull();
    })->with('selections');

    it('reports an exception and carries on with --continue-on-error', function (array $options): void {
        Exceptions::fake();

        $command = recordTenants(['a' => fn (): int => throw new RuntimeException('boom')]);

        $this->artisan('test:record', [...$options, '--continue-on-error' => true])
            ->expectsOutputToContain('Tenant [a] failed: boom')
            ->assertExitCode(1);

        expect($command->ran)->toBe(($this->ids)('a', 'b', 'c'))
            ->and(tenant())->toBeNull();

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (RuntimeException $runtimeException): bool => $runtimeException->getMessage() === 'boom');
    })->with('selections');

    it('carries on after `$this->fail()` without reporting it', function (): void {
        Exceptions::fake();

        $command = recordTenants(['a' => fn (Command $command): int => $command->fail('nothing to do')]);

        $this->artisan('test:record', ['--all' => true, '--continue-on-error' => true])
            ->expectsOutputToContain('Tenant [a] failed: nothing to do')
            ->assertExitCode(1);

        expect($command->ran)->toBe(($this->ids)('a', 'b', 'c'));

        Exceptions::assertNothingReported();
    });

    it('stops at a tenant that does not exist unless told to continue', function (): void {
        $command = recordTenants();

        $this->artisan('test:record', ['--tenant' => ['a', 'ghost', 'b']])
            ->expectsOutputToContain('Tenant [ghost] was not found.')
            ->assertExitCode(1);

        expect($command->ran)->toBe(($this->ids)('a'));

        $command->ran = [];

        $this->artisan('test:record', ['--tenant' => ['a', 'ghost', 'b'], '--continue-on-error' => true])->assertExitCode(1);

        expect($command->ran)->toBe(($this->ids)('a', 'b'));
    });

    it('refuses to run without a choice of tenants', function (): void {
        $command = recordTenants();

        $this->artisan('test:record')
            ->expectsOutputToContain('--tenant or --all')
            ->assertExitCode(Command::INVALID);

        expect($command->ran)->toBe([]);
    });

    it('succeeds with --all when there are no tenants', function (): void {
        Tenant::query()->delete();

        recordTenants();

        $this->artisan('test:record', ['--all' => true])->assertExitCode(0);
    });

    it('reaches tenants beyond the first chunk', function (): void {
        DB::table('tenants')->insert(array_map(fn (int $i): array => ['slug' => "t{$i}", 'name' => "T{$i}"], range(1, 120)));

        $command = recordTenants();

        $this->artisan('test:record', ['--all' => true])->assertExitCode(0);

        expect($command->ran)->toHaveCount(123)
            ->and(array_unique($command->ran))->toHaveCount(123);
    });
});

describe('tenancy:run', function (): void {
    beforeEach(function (): void {
        $this->calls = new ArrayObject;
        $calls = $this->calls;

        Artisan::command('test:send {to?} {--force} {--subject=} {--exit=0}', function () use ($calls): int {
            /** @var Command $this */
            $calls[] = [tenant_id(), $this->argument('to'), $this->option('force'), $this->option('subject')];

            return (int) $this->option('exit');
        });
    });

    it('passes arguments and options to the command', function (array $options): void {
        $this->artisan('tenancy:run', ['task' => 'test:send ops --force --subject="Hello there"', ...$options])->assertExitCode(0);

        expect($this->calls->getArrayCopy())->toBe(array_map(
            fn (mixed $id): array => [$id, 'ops', true, 'Hello there'],
            ($this->ids)('a', 'b', 'c'),
        ));
    })->with('selections');

    it('runs a plain command name', function (): void {
        $this->artisan('tenancy:run', ['task' => 'test:send', '--tenant' => ['b']])->assertExitCode(0);

        expect($this->calls->getArrayCopy())->toBe([[$this->b->getKey(), null, false, null]]);
    });

    it('exits with the code of the command', function (array $options): void {
        $this->artisan('tenancy:run', ['task' => 'test:send --exit=4', ...$options])->assertExitCode(4);

        expect($this->calls)->toHaveCount(1);

        $this->artisan('tenancy:run', ['task' => 'test:send --exit=4', ...$options, '--continue-on-error' => true])->assertExitCode(4);

        expect($this->calls)->toHaveCount(4);
    })->with('selections');

    it('throws for a command that does not exist', function (): void {
        Artisan::call('tenancy:run', ['task' => 'test:ghost --force', '--all' => true]);
    })->throws(CommandNotFoundException::class);

    it('passes on the options every command has', function (string $task, array $options, array $expected): void {
        $seen = [];

        Artisan::command('test:context', function () use (&$seen): void {
            /** @var Command $this */
            $seen = [$this->option('no-interaction'), $this->option('quiet'), new ReflectionProperty(Command::class, 'input')->getValue($this)->isInteractive()];
        });

        $this->artisan('tenancy:run', ['task' => $task, '--tenant' => ['a'], ...$options])->assertExitCode(0);

        expect($seen)->toBe($expected);
    })->with([
        'none' => ['test:context', [], [false, false, true]],
        'given to tenancy:run' => ['test:context', ['--no-interaction' => true, '--quiet' => true], [true, true, false]],
        'given in the task' => ['test:context -n', [], [true, false, false]],
    ]);

    it('answers a prompt of the command for each tenant', function (): void {
        $answers = [];

        Artisan::command('test:ask', function () use (&$answers): void {
            /** @var Command $this */
            $answers[] = $this->ask('Name?');
        });

        $this->artisan('tenancy:run', ['task' => 'test:ask', '--tenant' => ['a', 'b']])
            ->expectsQuestion('Name?', 'one')
            ->expectsQuestion('Name?', 'two')
            ->assertExitCode(0);

        expect($answers)->toBe(['one', 'two']);
    });
});
