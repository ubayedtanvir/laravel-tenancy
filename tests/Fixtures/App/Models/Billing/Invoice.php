<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\App\Models\Billing;

/**
 * Tenant-scoped model in a subfolder. Only the audit's own discovery may
 * load it, so tests must not reference the class.
 */
final class Invoice extends Document {}
