<?php

namespace Tests\Feature\Integrations\Mcp;

use App\Models\McpAccessToken;
use App\Models\ShipmentMovementObservation;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class ExpensiveShipmentsToolTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string TOKEN = 'ops_expensive_shipments';

    private function storeWithToken(): Store
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_timezone' => 'UTC']);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', self::TOKEN)]);

        return $store;
    }

    /** @param array<string, mixed> $label */
    private function shipment(Store $store, int $number, string $amount, int $grams = 700, array $label = []): void
    {
        ShipmentMovementObservation::factory()->forAccount($store)->create([
            'order_number' => (string) $number, 'shipment_id' => (string) $number,
            'tracking_number' => 'TRK-'.$number, 'destination_country' => 'US', ...$label,
        ]);
        ShippingBillingEntry::factory()->forAccount($store)->create([
            'order_number' => (string) $number, 'shipment_id' => (string) $number, 'tracking_number' => 'TRK-'.$number,
            'posted_at' => today()->toDateString(), 'amount' => $amount, 'carrier' => 'ups', 'service' => 'ground',
            'weight_evidence' => ['billable_weight' => (string) $grams, 'billable_weight_unit' => 'grams'],
        ]);
    }

    /** @param list<string> $amounts */
    private function cohort(Store $store, int $firstNumber, array $amounts, int $grams = 700): void
    {
        foreach ($amounts as $offset => $amount) {
            $this->shipment($store, $firstNumber + $offset, $amount, $grams);
        }
    }

    /** @return array<string, mixed> */
    private function callTool(): array
    {
        $response = $this->withToken(self::TOKEN)->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'expensive-shipments-tool'],
        ])->assertOk()->assertJsonPath('result.isError', false);

        return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_a_cost_of_exactly_one_and_a_half_times_the_peer_median_is_flagged(): void
    {
        $store = $this->storeWithToken();
        $this->cohort($store, 8501, ['10', '10', '10', '10', '10', '15']);

        $rows = $this->callTool()['rows'];

        $this->assertSame(['8506'], array_column($rows, 'order_number'));
        $this->assertSame('5.000000', $rows[0]['above_median']);
        $this->assertSame(500, $rows[0]['weight_band_start_g']);
    }

    public function test_a_cost_just_below_one_and_a_half_times_the_median_is_not_flagged(): void
    {
        $store = $this->storeWithToken();
        $this->cohort($store, 8511, ['10', '10', '10', '10', '10', '14.99']);

        $report = $this->callTool();

        $this->assertSame([], $report['rows']);
        $this->assertSame(6, $report['cohort_samples']);
    }

    public function test_fewer_than_five_peers_never_produce_a_flag(): void
    {
        $store = $this->storeWithToken();
        $this->cohort($store, 8521, ['10', '10', '10', '10', '40']);

        $this->assertSame([], $this->callTool()['rows']);
    }

    public function test_shipments_in_different_500_gram_bands_are_not_peers(): void
    {
        $store = $this->storeWithToken();
        $this->cohort($store, 8531, ['10', '10', '10', '10', '10'], 499);
        $this->shipment($store, 8536, '40', 500);

        $this->assertSame([], $this->callTool()['rows']);
    }

    public function test_another_stores_shipments_are_neither_returned_nor_used_as_peers(): void
    {
        $store = $this->storeWithToken();
        $other = Store::factory()->create(['shopify_timezone' => 'UTC']);
        $this->cohort($other, 8541, ['10', '10', '10', '10', '10', '40']);
        $this->shipment($store, 8547, '40');

        $report = $this->callTool();

        $this->assertSame([], $report['rows']);
        $this->assertSame(1, $report['examined']);
    }

    public function test_voided_labels_and_mismatched_tracking_numbers_are_left_out_of_cohorts(): void
    {
        $store = $this->storeWithToken();
        $this->cohort($store, 8551, ['10', '10', '10', '10']);
        $this->shipment($store, 8555, '10', 700, ['classification' => 'voided']);
        $this->shipment($store, 8556, '10', 700, ['tracking_number' => 'OTHER-TRACK']);
        $this->shipment($store, 8557, '40');

        $report = $this->callTool();

        $this->assertSame([], $report['rows']);
        $this->assertSame(5, $report['cohort_samples']);
    }

    public function test_an_empty_store_reports_its_thirty_day_window(): void
    {
        $this->storeWithToken();

        $report = $this->callTool();

        $this->assertSame(['start_date' => '2026-09-29', 'end_date' => '2026-10-28', 'timezone' => 'UTC'], $report['window']);
        $this->assertSame([], $report['rows']);
        $this->assertFalse($report['partial']);
    }
}
