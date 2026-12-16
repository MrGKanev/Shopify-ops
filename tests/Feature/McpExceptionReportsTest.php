<?php

namespace Tests\Feature;

use App\Application\Reports\ReportResult;
use App\Application\Reports\RunReturnRmaReport;
use App\Integrations\Mcp\ArchiveCatalogSearch;
use App\Integrations\Mcp\ArchiveKlaviyoResult;
use App\Models\McpAccessToken;
use App\Models\McpConnection;
use App\Models\OrderObservation;
use App\Models\PackingSession;
use App\Models\ShipmentMovementObservation;
use App\Models\ShippingBillingEntry;
use App\Models\WarehouseReceipt;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Client\Schema\ToolResult;
use Tests\TestCase;

class McpExceptionReportsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_packed_orders_require_a_subsequent_unaccepted_check(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        foreach (['7101', '7102', '7103'] as $number) {
            PackingSession::factory()->for($store)->create(['order_number' => '#'.$number, 'status' => 'verified', 'verified_at' => now()->subHours(6)]);
        }
        ShipmentMovementObservation::factory()->forAccount($store)->create(['order_number' => '7101', 'classification' => 'acceptance_grace', 'warehouse_id' => '29']);
        ShipmentMovementObservation::factory()->forAccount($store)->create(['order_number' => '7102', 'classification' => 'no_acceptance_record', 'checked_at' => now()->subDay()]);
        ShipmentMovementObservation::factory()->forAccount($store)->create(['order_number' => '7103', 'classification' => 'delivered']);

        $response = $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'packed-awaiting-handoff'))->assertOk()
            ->assertSeeText('#7101')->assertDontSee('#7102')->assertDontSee('#7103');
        $this->assertSame('29', $response->viewData('result')['rows'][0]['warehouse_id']);
    }

    public function test_expensive_shipments_use_only_comparable_peers_and_exclude_the_target_from_its_median(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $day = today($store->shopTimezone())->toDateString();
        foreach (range(7201, 7207) as $number) {
            ShipmentMovementObservation::factory()->forAccount($store)->create([
                'order_number' => (string) $number, 'shipment_id' => (string) $number,
                'tracking_number' => 'BILL-'.$number, 'destination_country' => $number === 7207 ? 'CA' : 'US',
            ]);
            ShippingBillingEntry::factory()->forAccount($store)->create([
                'order_number' => (string) $number, 'shipment_id' => (string) $number,
                'tracking_number' => 'BILL-'.$number, 'posted_at' => $day, 'amount' => $number >= 7206 ? '20' : '10',
                'carrier' => 'ups', 'service' => 'ground', 'weight_evidence' => ['billable_weight' => '700', 'billable_weight_unit' => 'grams'],
            ]);
        }

        $response = $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'expensive-shipments'))->assertOk()
            ->assertSeeText('#7206')->assertDontSee('#7207')->assertDontSee('BILL-7206');
        $rows = $response->viewData('result')['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame(5, $rows[0]['peer_count']);
        $this->assertSame('10.000000', $rows[0]['peer_median']);
    }

    public function test_refunds_distinguish_unlinked_returns_and_skip_unreversed_receipts(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        foreach (['7301', '7302', '7303'] as $number) {
            OrderObservation::factory()->for($store)->create(['order_number' => $number, 'shopify_id' => $number, 'summary' => ['financial_status' => 'refunded']]);
        }
        $run = $store->reportRuns()->create([
            'tool' => 'return_rma', 'report' => RunReturnRmaReport::class,
            'arguments' => [], 'arguments_hash' => hash('sha256', 'refund-review-test'), 'status' => 'running',
        ]);
        $run->storeResult(new ReportResult(rows: [], scanned: 2, meta: ['returnReferences' => [
            ['return_gid' => 'gid://shopify/Return/7301', 'shopify_id' => '7301', 'status' => 'OPEN', 'has_return_lines' => true],
            ['return_gid' => 'gid://shopify/Return/7302', 'shopify_id' => '7302', 'status' => 'OPEN', 'has_return_lines' => true],
        ]]));
        WarehouseReceipt::factory()->for($store)->create(['return_gid' => 'gid://shopify/Return/7302']);

        $response = $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'refunds-without-receipt'))->assertOk()
            ->assertSeeText('No local warehouse receipt')->assertSeeText('Return link unverified')->assertDontSee('#7302');
        $this->assertEquals(['7301' => 'no_local_warehouse_receipt', '7303' => 'return_link_unverified'], array_column($response->viewData('result')['rows'], 'status', 'order_number'));
    }

    public function test_klaviyo_review_uses_latest_live_flow_metadata_and_matching_weekly_rates(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_timezone' => 'UTC']);
        $this->travelTo('2026-10-29 12:00:00 UTC');
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'klaviyo', 'credentials' => ['authorization_id' => 'active']]);
        $archive = app(ArchiveKlaviyoResult::class);
        $archive->handle($connection, 'get_flows', [], new ToolResult([], false, ['flows' => [
            ['id' => 'flow-live', 'name' => 'Welcome flow', 'status' => 'live'],
            ['id' => 'flow-draft', 'name' => 'Draft flow', 'status' => 'draft'],
        ]]));
        foreach ([['2026-10-15', '2026-10-21', 1], ['2026-10-22', '2026-10-28', 7]] as [$start, $end, $bounced]) {
            $archive->handle($connection, 'get_flow_report', [
                'timeframe' => ['start' => $start, 'end' => $end], 'timezone' => 'UTC', 'currency' => 'USD',
                'attribution_window' => '7d', 'conversion_metric_id' => 'order',
            ], new ToolResult([], false, ['results' => array_map(fn (string $flow): array => [
                'groupings' => ['flow_id' => $flow], 'statistics' => ['recipients' => 120, 'bounced' => $bounced],
            ], ['flow-live', 'flow-draft'])]));
        }

        $response = $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'klaviyo-flows-needing-review'))->assertOk()
            ->assertSeeText('Welcome flow')->assertDontSee('Draft flow');
        $this->assertSame(5.83, $response->viewData('result')['rows'][0]['current_bounce_pct']);
    }

    public function test_catalog_flags_missing_market_fields_without_treating_free_or_unavailable_as_missing(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_store' => 'example']);
        config(['services.shopify.catalog_archive_stores' => 'example']);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        app(ArchiveCatalogSearch::class)->handle($connection, 'search_catalog', ['catalog' => ['context' => ['address_country' => 'US']]], new ToolResult([], false, [
            'products' => [[
                'id' => 'gid://shopify/Product/101', 'title' => 'Test product',
                'variants' => [
                    ['id' => 'gid://shopify/ProductVariant/201', 'sku' => 'MISSING'],
                    ['id' => 'gid://shopify/ProductVariant/202', 'sku' => 'FREE', 'price' => ['amount' => 0, 'currency' => 'USD'], 'availability' => ['available' => false]],
                ],
            ]],
        ]));

        $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'catalog-sale-issues'))->assertOk()
            ->assertSeeText('MISSING')->assertSeeText('Sellability not reported')->assertDontSee('FREE');
    }

    public function test_read_only_exception_tools_run_without_arguments_or_upstream_calls(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_exception_reports')]);
        Http::preventStrayRequests();
        foreach (['packed-awaiting-handoff-tool', 'expensive-shipments-tool', 'refunds-without-receipt-tool', 'klaviyo-flows-needing-review-tool', 'catalog-sale-issues-tool'] as $name) {
            $this->withToken('ops_exception_reports')->postJson('/mcp/ops', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name],
            ])->assertOk()->assertJsonPath('result.isError', false);
        }
        Http::assertNothingSent();
    }
}
