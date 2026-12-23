<?php

namespace Tests\Feature;

use App\Models\ShipmentMovementObservation;
use App\Models\Store;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UnifyShipStationAccountFingerprintsMigrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_movement_rows_of_a_padded_key_move_to_the_canonical_fingerprint(): void
    {
        $store = Store::factory()->create(['shipstation_api_key' => " padded-key\t", 'store_number' => '3']);
        $untrimmed = hash('sha256', " padded-key\t|3");
        $rotated = hash('sha256', 'rotated-key|3');
        $observation = ShipmentMovementObservation::factory()->for($store)->create(['account_fingerprint' => $untrimmed]);
        $previousAccount = ShipmentMovementObservation::factory()->for($store)->create(['account_fingerprint' => $rotated]);
        $this->transition($store, $untrimmed);
        $this->dailyCheck($store, $untrimmed, 'first', 'recent_progress', '2026-12-20 10:00:00');

        $this->migration()->up();
        $this->migration()->up();

        $canonical = ShipmentMovementObservation::accountFingerprint($store);
        $this->assertSame([$observation->id], $store->shipmentMovementObservations()->forStoreAccount($store)->pluck('id')->all());
        $this->assertSame($rotated, $previousAccount->fresh()->account_fingerprint);
        $this->assertSame([$canonical], DB::table('shipment_movement_transitions')->where('store_id', $store->id)->pluck('account_fingerprint')->all());
        $this->assertSame([$canonical], DB::table('shipment_daily_checks')->where('store_id', $store->id)->pluck('account_fingerprint')->all());
    }

    public function test_the_most_recent_daily_check_wins_when_both_fingerprints_recorded_one(): void
    {
        $store = Store::factory()->create(['shipstation_api_key' => 'padded-key ', 'store_number' => '3']);
        $untrimmed = hash('sha256', 'padded-key |3');
        $canonical = ShipmentMovementObservation::accountFingerprint($store);
        $this->dailyCheck($store, $untrimmed, 'newer-untrimmed', 'stalled', '2026-12-20 12:00:00');
        $this->dailyCheck($store, $canonical, 'newer-untrimmed', 'recent_progress', '2026-12-20 09:00:00');
        $this->dailyCheck($store, $untrimmed, 'newer-canonical', 'stalled', '2026-12-20 08:00:00');
        $this->dailyCheck($store, $canonical, 'newer-canonical', 'delivered', '2026-12-20 11:00:00');

        $this->migration()->up();

        $checks = DB::table('shipment_daily_checks')->where('store_id', $store->id)->orderBy('identity')->get();
        $this->assertSame([$canonical, $canonical], $checks->pluck('account_fingerprint')->all());
        $this->assertSame(['newer-canonical' => 'delivered', 'newer-untrimmed' => 'stalled'], $checks->pluck('classification', 'identity')->all());
    }

    public function test_stores_with_clean_keys_or_without_credentials_are_left_unchanged(): void
    {
        $clean = Store::factory()->create(['shipstation_api_key' => 'clean-key']);
        $unconfigured = Store::factory()->create(['shipstation_api_key' => null]);
        $cleanRow = ShipmentMovementObservation::factory()->forAccount($clean)->create();
        $unconfiguredRow = ShipmentMovementObservation::factory()->for($unconfigured)->create(['account_fingerprint' => hash('sha256', 'unknown')]);

        $this->migration()->up();

        $this->assertSame(ShipmentMovementObservation::accountFingerprint($clean), $cleanRow->fresh()->account_fingerprint);
        $this->assertSame(hash('sha256', 'unknown'), $unconfiguredRow->fresh()->account_fingerprint);
    }

    private function transition(Store $store, string $fingerprint): void
    {
        DB::table('shipment_movement_transitions')->insert(['store_id' => $store->id, 'account_fingerprint' => $fingerprint, 'case_fingerprint' => hash('sha256', 'case'), 'shipment_id' => '1', 'order_number' => '1001', 'classification' => 'stalled', 'observed_at' => '2026-12-20 10:00:00']);
    }

    private function dailyCheck(Store $store, string $fingerprint, string $identity, string $classification, string $checkedAt): void
    {
        DB::table('shipment_daily_checks')->insert(['store_id' => $store->id, 'account_fingerprint' => $fingerprint, 'identity' => $identity, 'day' => '2026-12-20', 'timezone' => 'UTC', 'classification' => $classification, 'checked_at' => $checkedAt]);
    }

    private function migration(): Migration
    {
        return require glob(database_path('migrations/*unify_shipstation_account_fingerprints.php'))[0];
    }
}
