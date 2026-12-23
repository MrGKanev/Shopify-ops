<?php

namespace Tests\Feature\Integrations\Mcp;

use App\Models\McpAccessToken;
use App\Models\ShipmentMovementObservation;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class VoidedLabelsWithoutCreditToolTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string TOKEN = 'ops_voided_labels';

    private function storeWithToken(): Store
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_timezone' => 'UTC']);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', self::TOKEN)]);

        return $store;
    }

    private function voidedLabel(Store $store, string $shipment, int $daysAgo, ?string $charge = '10', int $charges = 1): void
    {
        ShipmentMovementObservation::factory()->forAccount($store)->create([
            'order_number' => $shipment, 'shipment_id' => $shipment, 'classification' => 'voided', 'checked_at' => now()->subDays($daysAgo),
        ]);
        if ($charge !== null) {
            ShippingBillingEntry::factory()->forAccount($store)->count($charges)->create([
                'order_number' => $shipment, 'shipment_id' => $shipment, 'posted_at' => '2026-10-01', 'amount' => $charge,
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function callTool(): array
    {
        $response = $this->withToken(self::TOKEN)->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'voided-labels-without-credit-tool'],
        ])->assertOk()->assertJsonPath('result.isError', false);

        return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_a_void_without_credit_is_reported_from_exactly_fourteen_days_after_confirmation(): void
    {
        $store = $this->storeWithToken();
        $this->voidedLabel($store, '8301', 14);
        $this->voidedLabel($store, '8302', 13);

        $report = $this->callTool();

        $this->assertSame(['8301'], array_column($report['rows'], 'shipment_id'));
        $this->assertSame('no_credit_after_review_window', $report['rows'][0]['basis']);
        $this->assertSame(today()->toDateString(), $report['rows'][0]['due_date']);
        $this->assertSame('10.000000', $report['rows'][0]['charge']);
        $this->assertSame(2, $report['examined']);
    }

    public function test_another_stores_uncredited_voids_are_never_returned(): void
    {
        $this->storeWithToken();
        $this->voidedLabel(Store::factory()->create(['shopify_timezone' => 'UTC']), '8311', 20);

        $report = $this->callTool();

        $this->assertSame([], $report['rows']);
        $this->assertSame(0, $report['examined']);
    }

    public function test_any_partial_credit_or_a_zero_charge_keeps_a_void_off_the_fallback_list(): void
    {
        $store = $this->storeWithToken();
        $this->voidedLabel($store, '8321', 20);
        ShippingBillingEntry::factory()->forAccount($store)->create([
            'order_number' => '8321', 'shipment_id' => '8321', 'posted_at' => '2026-10-20', 'type' => 'label_refund', 'amount' => '4',
        ]);
        $this->voidedLabel($store, '8322', 20, '0');

        $report = $this->callTool();

        $this->assertSame([], $report['rows']);
        $this->assertSame(0, $report['unverified']);
    }

    public function test_voids_without_exactly_one_matching_charge_are_counted_as_unverified(): void
    {
        $store = $this->storeWithToken();
        $this->voidedLabel($store, '8331', 20, null);
        $this->voidedLabel($store, '8332', 20, '10', 2);

        $report = $this->callTool();

        $this->assertSame([], $report['rows']);
        $this->assertSame(2, $report['unverified']);
    }

    public function test_an_empty_store_returns_no_rows(): void
    {
        $this->storeWithToken();

        $this->assertSame(['source_coverage' => 'local_void_confirmations_and_imported_billing', 'examined' => 0, 'unverified' => 0, 'rows' => [], 'page' => 1, 'has_more' => false], $this->callTool());
    }
}
