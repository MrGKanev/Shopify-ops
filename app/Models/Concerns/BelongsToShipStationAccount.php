<?php

namespace App\Models\Concerns;

use App\Models\Store;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Rows recorded for one ShipStation account of a store, identified by the store's account fingerprint.
 */
trait BelongsToShipStationAccount
{
    /**
     * The fingerprint of the ShipStation account a store currently uses: its API key, trimmed as
     * ShipStationClientFactory sends it, and its store number. Every table with an account_fingerprint
     * column stores this value, so raw queries on those tables must use it too.
     */
    public static function accountFingerprint(Store $store): string
    {
        return hash('sha256', trim((string) $store->shipstation_api_key).'|'.(string) $store->store_number);
    }

    /** @param Builder<static> $query */
    #[Scope]
    protected function forStoreAccount(Builder $query, Store $store): void
    {
        $query->where($query->qualifyColumn('account_fingerprint'), static::accountFingerprint($store));
    }
}
