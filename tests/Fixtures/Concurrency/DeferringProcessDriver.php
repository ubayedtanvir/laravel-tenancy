<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Concurrency;

use Carbon\CarbonInterval;
use Closure;
use Illuminate\Contracts\Concurrency\Driver;
use Illuminate\Support\Defer\DeferredCallback;
use Laravel\SerializableClosure\SerializableClosure;
use LogicException;

/**
 * Stands in for the process driver: serializes deferred tasks the way it
 * does, so a test can run them later as a fresh child process would.
 */
final class DeferringProcessDriver implements Driver
{
    /** @var list<string> */
    public static array $serialized = [];

    /**
     * @param  Closure|array<array-key, Closure>  $tasks
     * @return array<array-key, mixed>
     */
    public function run(Closure|array $tasks, CarbonInterval|int|null $timeout = null): array
    {
        throw new LogicException('Not used.');
    }

    /**
     * @param  Closure|array<array-key, Closure>  $tasks
     */
    public function defer(Closure|array $tasks): DeferredCallback
    {
        foreach (\is_array($tasks) ? $tasks : [$tasks] as $task) {
            self::$serialized[] = serialize(new SerializableClosure($task));
        }

        return new DeferredCallback(static fn (): null => null);
    }

    /**
     * Run every deferred task, as the child process would.
     */
    public static function runChildren(): void
    {
        foreach (self::$serialized as $serialized) {
            $closure = unserialize($serialized);

            if ($closure instanceof SerializableClosure) {
                $closure();
            }
        }

        self::$serialized = [];
    }
}
