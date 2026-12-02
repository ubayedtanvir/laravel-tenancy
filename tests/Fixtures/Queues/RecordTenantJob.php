<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;

class RecordTenantJob implements ShouldQueue
{
    use Queueable;

    /**
     * @var list<array{tenant: int|string|null, level: int}>
     */
    public static array $runs = [];

    public function handle(): void
    {
        self::$runs[] = ['tenant' => Tenancy::id(), 'level' => DB::transactionLevel()];
    }
}
