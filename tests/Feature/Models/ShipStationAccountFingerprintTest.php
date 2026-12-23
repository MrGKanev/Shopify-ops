<?php

namespace Tests\Feature\Models;

use App\Application\Reports\RecordShipmentWeightDeclaration;
use App\Models\ShipmentMovementObservation;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ShipStationAccountFingerprintTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_whitespace_around_the_api_key_does_not_change_the_account_fingerprint(): void
    {
        $padded = Store::factory()->make(['shipstation_api_key' => "  account-key\n", 'store_number' => '7']);
        $clean = Store::factory()->make(['shipstation_api_key' => 'account-key', 'store_number' => '7']);

        $this->assertSame(hash('sha256', 'account-key|7'), ShippingBillingEntry::accountFingerprint($padded));
        $this->assertSame(ShippingBillingEntry::accountFingerprint($clean), ShippingBillingEntry::accountFingerprint($padded));
        $this->assertSame(ShippingBillingEntry::accountFingerprint($padded), ShipmentMovementObservation::accountFingerprint($padded));
    }

    public function test_movement_billing_and_weight_rows_of_a_padded_key_share_one_account(): void
    {
        $store = Store::factory()->create(['shipstation_api_key' => ' account-key ']);
        $observation = ShipmentMovementObservation::factory()->forAccount($store)->create();
        $entry = ShippingBillingEntry::factory()->forAccount($store)->create();
        app(RecordShipmentWeightDeclaration::class)->handle($store, '#1001', '42', ['shipmentId' => 123]);

        $this->assertSame([$observation->id], $store->shipmentMovementObservations()->forStoreAccount($store)->pluck('id')->all());
        $this->assertSame([$entry->id], $store->shippingBillingEntries()->forStoreAccount($store)->pluck('id')->all());
        $this->assertSame([$observation->account_fingerprint], DB::table('shipment_weight_declarations')->where('store_id', $store->id)->pluck('account_fingerprint')->all());
    }
}
