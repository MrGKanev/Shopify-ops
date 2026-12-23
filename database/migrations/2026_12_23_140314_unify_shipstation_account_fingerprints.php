<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Moves shipment movement rows to the canonical ShipStation account fingerprint.
 *
 * Shipment movement observations, transitions and daily checks were fingerprinted with the untrimmed API
 * key, while billing entries, weight declarations and daily rollups always used the trimmed key that
 * ShipStation is called with. For a store whose current key has surrounding whitespace the two differ, so
 * its movement rows are rewritten from the untrimmed to the trimmed fingerprint. Rows recorded under an
 * earlier, rotated key cannot be recomputed and keep their fingerprint, as they did before.
 *
 * Only shipment_daily_checks has the fingerprint in a unique key. When a check already exists under the
 * trimmed fingerprint for the same timezone, day and shipment, the most recent check wins and the other
 * row is removed. Running the migration again finds no untrimmed rows and changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('stores')->whereNotNull('shipstation_api_key')->select(['id', 'shipstation_api_key', 'store_number'])
            ->chunkById(100, function ($stores): void {
                foreach ($stores as $store) {
                    try {
                        $apiKey = Crypt::decryptString((string) $store->shipstation_api_key);
                    } catch (DecryptException) {
                        continue;
                    }
                    $untrimmed = hash('sha256', $apiKey.'|'.(string) $store->store_number);
                    $trimmed = hash('sha256', trim($apiKey).'|'.(string) $store->store_number);
                    if ($untrimmed !== $trimmed) {
                        DB::transaction(fn () => $this->moveStoreRows((int) $store->id, $untrimmed, $trimmed));
                    }
                }
            });
    }

    /**
     * Fingerprints are one-way hashes of a secret, so the untrimmed value cannot be restored without the old
     * formula; nothing reads it any more, so rolling back leaves the canonical fingerprints in place.
     */
    public function down(): void {}

    private function moveStoreRows(int $storeId, string $untrimmed, string $trimmed): void
    {
        $collisions = DB::table('shipment_daily_checks as untrimmed')
            ->join('shipment_daily_checks as trimmed', function ($join) use ($trimmed): void {
                $join->on('trimmed.store_id', '=', 'untrimmed.store_id')->on('trimmed.timezone', '=', 'untrimmed.timezone')
                    ->on('trimmed.day', '=', 'untrimmed.day')->on('trimmed.identity', '=', 'untrimmed.identity')
                    ->where('trimmed.account_fingerprint', '=', $trimmed);
            })
            ->where('untrimmed.store_id', $storeId)->where('untrimmed.account_fingerprint', $untrimmed)
            ->get(['untrimmed.timezone', 'untrimmed.day', 'untrimmed.identity', 'untrimmed.classification', 'untrimmed.checked_at', 'trimmed.checked_at as trimmed_checked_at']);

        foreach ($collisions as $collision) {
            $key = ['store_id' => $storeId, 'timezone' => $collision->timezone, 'day' => $collision->day, 'identity' => $collision->identity];
            if (strtotime((string) $collision->checked_at) > strtotime((string) $collision->trimmed_checked_at)) {
                DB::table('shipment_daily_checks')->where($key)->where('account_fingerprint', $trimmed)
                    ->update(['classification' => $collision->classification, 'checked_at' => $collision->checked_at]);
            }
            DB::table('shipment_daily_checks')->where($key)->where('account_fingerprint', $untrimmed)->delete();
        }

        foreach (['shipment_daily_checks', 'shipment_movement_observations', 'shipment_movement_transitions'] as $table) {
            DB::table($table)->where('store_id', $storeId)->where('account_fingerprint', $untrimmed)->update(['account_fingerprint' => $trimmed]);
        }
    }
};
