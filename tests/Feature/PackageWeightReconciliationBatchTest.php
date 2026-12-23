<?php

namespace Tests\Feature;

use App\Application\Reports\ReconcilePackageWeights;
use App\Application\Reports\RecordShipmentWeightDeclaration;
use App\Models\PackageMeasurement;
use App\Models\PackingSession;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PackageWeightReconciliationBatchTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_operations_review_reconciles_package_weights_within_a_fixed_query_budget(): void
    {
        [$user, $store] = $this->userWithStore(operator: true);
        foreach (range(1, 16) as $number) {
            $this->recordLinkedShipment($store, (string) (2000 + $number), (string) (500 + $number));
        }

        $this->actingAs($user);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->get(route('operations.review'));
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $response->assertOk();
        $packaging = $response->viewData('localOverview')['packaging'];
        $this->assertSame(16, $packaging['declared']);
        $this->assertSame(15, $packaging['examined']);
        $this->assertSame(15, $packaging['compared']);
        $this->assertTrue($packaging['partial']);
        $this->assertLessThanOrEqual(24, $queries, "The operations review ran {$queries} queries; the budget is 24.");
    }

    public function test_batched_reconciliation_keeps_each_orders_page_and_evidence_separate(): void
    {
        [, $store] = $this->userWithStore(operator: true);
        $this->recordLinkedShipment($store, '3001', '700');
        foreach (range(1, 11) as $shipment) {
            app(RecordShipmentWeightDeclaration::class)->handle($store, '3002', '43', [
                'shipmentId' => 800 + $shipment, 'trackingNumber' => 'BULK-'.$shipment, 'packageCount' => 1, 'weight' => ['value' => 1, 'units' => 'pounds'],
            ]);
        }

        $results = app(ReconcilePackageWeights::class)->handleMany($store, ['3001', '3002', '3003']);
        $secondPage = app(ReconcilePackageWeights::class)->handle($store, '3002', 2);

        $this->assertSame(['3001', '3002', '3003'], array_map('strval', array_keys($results)));
        $this->assertSame('package_linked', $results['3001']['shipments'][0]['link_status']);
        $this->assertSame(1, $results['3001']['observed_measurements']);
        $this->assertEquals(100, $results['3001']['shipments'][0]['declared_minus_measured_g']);
        $this->assertFalse($results['3001']['has_more']);
        $this->assertCount(10, $results['3002']['shipments']);
        $this->assertTrue($results['3002']['has_more']);
        $this->assertSame(0, $results['3002']['observed_measurements']);
        $this->assertSame(['measurement_missing'], array_values(array_unique(array_column($results['3002']['shipments'], 'link_status'))));
        $this->assertSame([], $results['3003']['shipments']);
        $this->assertCount(1, $secondPage['shipments']);
        $this->assertSame(2, $secondPage['page']);
        $this->assertFalse($secondPage['has_more']);
        $this->assertEquals($results['3001'], app(ReconcilePackageWeights::class)->handle($store, '3001', 1));
    }

    public function test_billing_evidence_truncation_is_reported_per_order(): void
    {
        [, $store] = $this->userWithStore(operator: true);
        $this->recordLinkedShipment($store, '4001', '901');
        $this->recordLinkedShipment($store, '4002', '902');
        ShippingBillingEntry::query()->insert(ShippingBillingEntry::factory()->forAccount($store)->count(1000)
            ->raw(['shipment_id' => '901', 'order_number' => '4001', 'tracking_number' => 'TRACK-901', 'carrier' => 'ups']));

        $results = app(ReconcilePackageWeights::class)->handleMany($store, ['4001', '4002']);

        $this->assertTrue($results['4001']['billing_truncated']);
        $this->assertSame('billing_evidence_truncated', $results['4001']['shipments'][0]['link_status']);
        $this->assertFalse($results['4002']['billing_truncated']);
        $this->assertSame('package_linked', $results['4002']['shipments'][0]['link_status']);
    }

    private function recordLinkedShipment(Store $store, string $orderNumber, string $shipmentId): void
    {
        $tracking = 'TRACK-'.$shipmentId;
        $session = PackingSession::factory()->for($store)->create(['order_number' => '#'.$orderNumber]);
        PackageMeasurement::factory()->create(['packing_session_id' => $session->id, 'label_tracking_hash' => PackageMeasurement::trackingHash($tracking)]);
        app(RecordShipmentWeightDeclaration::class)->handle($store, $orderNumber, '42', [
            'shipmentId' => $shipmentId, 'trackingNumber' => $tracking, 'carrierCode' => 'ups', 'packageCount' => 1,
            'weight' => ['value' => '0.6', 'units' => 'kilograms'],
        ]);
        ShippingBillingEntry::factory()->forAccount($store)->create([
            'shipment_id' => $shipmentId, 'order_number' => $orderNumber, 'tracking_number' => $tracking, 'carrier' => 'ups',
            'weight_evidence' => ['actual_weight' => '0.55', 'actual_weight_unit' => 'kilograms', 'label_package_count' => '1'],
        ]);
    }
}
