<?php

namespace Tests\Feature\Integrations\Mcp;

use App\Application\Reports\ReportResult;
use App\Application\Reports\RunReturnRmaReport;
use App\Models\McpAccessToken;
use App\Models\OrderObservation;
use App\Models\Store;
use App\Models\WarehouseReceipt;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class RefundsWithoutReceiptToolTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string TOKEN = 'ops_refunds_without_receipt';

    private function storeWithToken(): Store
    {
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', self::TOKEN)]);

        return $store;
    }

    /** @param list<array{return_gid: string, shopify_id: string, status: string, has_return_lines: bool}> $references */
    private function returnReport(Store $store, array $references): void
    {
        $run = $store->reportRuns()->create([
            'tool' => 'return_rma', 'report' => RunReturnRmaReport::class, 'arguments' => [],
            'arguments_hash' => hash('sha256', 'refunds-tool-'.$store->id), 'status' => 'running',
        ]);
        $run->storeResult(new ReportResult(rows: [], scanned: count($references), meta: ['returnReferences' => $references]));
    }

    /** @return array{return_gid: string, shopify_id: string, status: string, has_return_lines: bool} */
    private function reference(string $order, string $suffix = '', string $status = 'OPEN', bool $lines = true): array
    {
        return ['return_gid' => 'gid://shopify/Return/'.$order.$suffix, 'shopify_id' => $order, 'status' => $status, 'has_return_lines' => $lines];
    }

    private function refundedOrder(Store $store, string $number, array $summary = ['financial_status' => 'refunded']): void
    {
        OrderObservation::factory()->for($store)->create(['order_number' => $number, 'shopify_id' => $number, 'summary' => $summary]);
    }

    /** @return array<string, string> order number => status, sorted by order number */
    private function statuses(): array
    {
        $response = $this->withToken(self::TOKEN)->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'refunds-without-receipt-tool'],
        ])->assertOk()->assertJsonPath('result.isError', false);

        $statuses = array_column(json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR)['rows'], 'status', 'order_number');
        ksort($statuses);

        return $statuses;
    }

    public function test_detects_full_partial_and_line_level_refunds_but_not_paid_orders(): void
    {
        $store = $this->storeWithToken();
        $this->refundedOrder($store, '8401');
        $this->refundedOrder($store, '8402', ['financial_status' => 'partially_refunded']);
        $this->refundedOrder($store, '8403', ['financial_status' => 'paid', 'refunds' => [['total_refunded' => '5.00']]]);
        $this->refundedOrder($store, '8404', ['financial_status' => 'paid', 'refunds' => [['total_refunded' => '0.00']]]);
        $this->refundedOrder($store, '8405', ['financial_status' => 'paid']);

        $this->assertSame([8401, 8402, 8403], array_keys($this->statuses()));
    }

    public function test_another_stores_refunds_reports_and_receipts_are_never_used(): void
    {
        $store = $this->storeWithToken();
        $other = Store::factory()->create();
        $this->refundedOrder($other, '8411');
        $this->returnReport($other, [$this->reference('8412')]);
        $this->refundedOrder($store, '8412');
        $this->returnReport($store, [$this->reference('8412')]);
        WarehouseReceipt::factory()->for($other)->create(['return_gid' => 'gid://shopify/Return/8412']);

        $this->assertSame(['8412' => 'no_local_warehouse_receipt'], $this->statuses());
    }

    public function test_a_reversed_receipt_does_not_count_as_received(): void
    {
        $store = $this->storeWithToken();
        $this->refundedOrder($store, '8421');
        $this->returnReport($store, [$this->reference('8421')]);
        $receipt = WarehouseReceipt::factory()->for($store)->create(['return_gid' => 'gid://shopify/Return/8421']);
        WarehouseReceipt::factory()->for($store)->create(['return_gid' => 'gid://shopify/Return/8421', 'reverses_id' => $receipt->id]);

        $this->assertSame(['8421' => 'no_local_warehouse_receipt'], $this->statuses());
    }

    public function test_ambiguous_declined_or_lineless_returns_are_reported_as_unverified_links(): void
    {
        $store = $this->storeWithToken();
        foreach (['8431', '8432', '8433'] as $number) {
            $this->refundedOrder($store, $number);
        }
        $this->returnReport($store, [
            $this->reference('8431', '-a'), $this->reference('8431', '-b', 'CLOSED'),
            $this->reference('8432', '', 'DECLINED'),
            $this->reference('8433', '', 'OPEN', false),
        ]);

        $this->assertSame(['8431' => 'return_link_unverified', '8432' => 'return_link_unverified', '8433' => 'return_link_unverified'], $this->statuses());
    }

    public function test_only_the_latest_observation_from_the_last_thirty_days_is_considered(): void
    {
        $store = $this->storeWithToken();
        OrderObservation::factory()->for($store)->create(['order_number' => '8441', 'shopify_id' => '8441', 'summary' => ['financial_status' => 'refunded'], 'observed_at' => now()->subDays(31)]);
        OrderObservation::factory()->for($store)->create(['order_number' => '8442', 'shopify_id' => '8442', 'summary' => ['financial_status' => 'refunded'], 'observed_at' => now()->subDays(2)]);
        OrderObservation::factory()->for($store)->create(['order_number' => '8442', 'shopify_id' => '8442', 'summary' => ['financial_status' => 'paid'], 'observed_at' => now()->subDay()]);

        $this->assertSame([], $this->statuses());
    }
}
