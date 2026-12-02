<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues;

use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

final class RecordTenantAfterCommitJob extends RecordTenantJob implements ShouldQueueAfterCommit {}
