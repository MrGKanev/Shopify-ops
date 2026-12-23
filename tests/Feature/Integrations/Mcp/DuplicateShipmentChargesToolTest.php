<?php

namespace Tests\Feature\Integrations\Mcp;

use App\Models\McpAccessToken;
use App\Models\ShipmentMovementObservation;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class DuplicateShipmentChargesToolTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string TOKEN = 'ops_duplicate_charges';

    /** @return array{0: User, 1: Store} */
    private function storeWithToken(): array
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_timezone' => 'UTC']);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', self::TOKEN)]);

        return [$operator, $store];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function callTool(array $arguments = []): array
    {
        $response = $this->withToken(self::TOKEN)->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'duplicate-shipment-charges-tool', 'arguments' => $arguments],
        ])->assertOk()->assertJsonPath('result.isError', false);

        return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_returns_orders_with_two_active_labels_or_a_twice_charged_shipment_for_the_token_store_only(): void
    {
        [, $store] = $this->storeWithToken();
        $other = Store::factory()->create();
        ShipmentMovementObservation::factory()->forAccount($store)->count(2)->create(['order_number' => '8101']);
        ShippingBillingEntry::factory()->forAccount($store)->count(2)->create(['order_number' => '8102', 'shipment_id' => '9102', 'posted_at' => today()->toDateString()]);
        ShipmentMovementObservation::factory()->forAccount($other)->count(2)->create(['order_number' => '8901']);
        ShippingBillingEntry::factory()->forAccount($other)->count(2)->create(['order_number' => '8902', 'shipment_id' => '9902', 'posted_at' => today()->toDateString()]);

        $report = $this->callTool();

        $this->assertSame(['8101', '8102'], array_column($report['rows'], 'order_number'));
        $this->assertSame([2, 0], array_column($report['rows'], 'active_label_count'));
        $this->assertSame([0, 1], array_column($report['rows'], 'duplicate_charged_shipments'));
        $this->assertFalse($report['has_more']);
    }

    public function test_records_from_a_previous_shipping_account_are_ignored(): void
    {
        [, $store] = $this->storeWithToken();
        ShipmentMovementObservation::factory()->for($store)->count(2)->create(['order_number' => '8111']);
        ShippingBillingEntry::factory()->for($store)->count(2)->create(['order_number' => '8112', 'posted_at' => today()->toDateString()]);

        $this->assertSame([], $this->callTool()['rows']);
    }

    public function test_a_voided_replacement_label_and_single_charges_per_shipment_are_not_duplicates(): void
    {
        [, $store] = $this->storeWithToken();
        ShipmentMovementObservation::factory()->forAccount($store)->create(['order_number' => '8121']);
        ShipmentMovementObservation::factory()->forAccount($store)->create(['order_number' => '8121', 'classification' => 'voided']);
        ShippingBillingEntry::factory()->forAccount($store)->create(['order_number' => '8122', 'shipment_id' => '9122', 'posted_at' => today()->toDateString()]);
        ShippingBillingEntry::factory()->forAccount($store)->create(['order_number' => '8122', 'shipment_id' => '9123', 'posted_at' => today()->toDateString()]);
        ShippingBillingEntry::factory()->forAccount($store)->create(['order_number' => '8123', 'shipment_id' => '9124', 'posted_at' => today()->toDateString()]);
        ShippingBillingEntry::factory()->forAccount($store)->create(['order_number' => '8123', 'shipment_id' => '9124', 'posted_at' => today()->toDateString(), 'excluded' => true]);

        $this->assertSame([], $this->callTool()['rows']);
    }

    public function test_only_duplicates_charged_within_the_last_thirty_days_are_reported(): void
    {
        [, $store] = $this->storeWithToken();
        $insideWindow = today()->subDays(29)->toDateString();
        $outsideWindow = today()->subDays(30)->toDateString();
        ShippingBillingEntry::factory()->forAccount($store)->count(2)->create(['order_number' => '8131', 'shipment_id' => '9131', 'posted_at' => $insideWindow]);
        ShippingBillingEntry::factory()->forAccount($store)->count(2)->create(['order_number' => '8132', 'shipment_id' => '9132', 'posted_at' => $outsideWindow]);
        ShipmentMovementObservation::factory()->forAccount($store)->count(2)->create(['order_number' => '8133', 'checked_at' => now()->subDays(31)]);

        $this->assertSame(['8131'], array_column($this->callTool()['rows'], 'order_number'));
    }

    public function test_pages_hold_twenty_orders(): void
    {
        [, $store] = $this->storeWithToken();
        foreach (range(8201, 8221) as $number) {
            ShipmentMovementObservation::factory()->forAccount($store)->count(2)->create(['order_number' => (string) $number]);
        }

        $first = $this->callTool();
        $second = $this->callTool(['page' => 2]);

        $this->assertCount(20, $first['rows']);
        $this->assertTrue($first['has_more']);
        $this->assertSame(['8221'], array_column($second['rows'], 'order_number'));
        $this->assertFalse($second['has_more']);
    }

    public function test_an_empty_store_returns_no_rows(): void
    {
        $this->storeWithToken();

        $report = $this->callTool();

        $this->assertSame([], $report['rows']);
        $this->assertFalse($report['billing_partial']);
        $this->assertSame(1, $report['page']);
    }
}
