<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Post;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Support\TenantProbe;

final class LifecycleJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public bool $throws = false) {}

    public function handle(): void
    {
        TenantProbe::record('handle');

        throw_if($this->throws, RuntimeException::class, 'The job failed.');
    }

    public function failed(Throwable $throwable): void
    {
        TenantProbe::record('failed');

        if (Tenancy::initialized()) {
            Post::query()->update(['title' => 'failed']);
        }
    }
}
