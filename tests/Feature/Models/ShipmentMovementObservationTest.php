<?php

namespace Tests\Feature\Models;

use App\Models\ShipmentMovementObservation;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class ShipmentMovementObservationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_shipment_checks_scope_to_their_own_account_fingerprint(): void
    {
        $store = Store::factory()->create(['shipstation_api_key' => 'current-key']);
        $current = ShipmentMovementObservation::factory()->for($store)->create(['account_fingerprint' => ShipmentMovementObservation::accountFingerprint($store)]);
        ShipmentMovementObservation::factory()->for($store)->create(['account_fingerprint' => hash('sha256', 'previous-account')]);

        $this->assertSame([$current->id], $store->shipmentMovementObservations()->forStoreAccount($store)->pluck('id')->all());
    }
}
