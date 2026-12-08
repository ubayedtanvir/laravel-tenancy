<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Support;

use Illuminate\Database\Eloquent\Model;
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;

/**
 * @internal
 */
final class TenantIdentity
{
    /**
     * Determine if two tenants are the same record.
     *
     * Records of different models can share a key (user 7 and team 7), so
     * the key alone never identifies a tenant. Keys are compared as strings,
     * since one may arrive as int and the other as string.
     */
    public static function same(IsTenant $first, IsTenant $second): bool
    {
        if ((string) $first->getKey() !== (string) $second->getKey()) {
            return false;
        }

        if ($first instanceof Model && $second instanceof Model) {
            return $first->getTable() === $second->getTable()
                && $first->getConnectionName() === $second->getConnectionName();
        }

        return $first::class === $second::class;
    }
}
