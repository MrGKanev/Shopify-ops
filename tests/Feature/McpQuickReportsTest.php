<?php

namespace Tests\Feature;

use App\Application\Reports\LocalOperationsRollups;
use App\Application\Reports\RecordShipmentWeightDeclaration;
use App\Integrations\Mcp\ArchiveCatalogSearch;
use App\Integrations\Mcp\ArchiveKlaviyoResult;
use App\Models\McpAccessToken;
use App\Models\McpConnection;
use App\Models\OperationalIssue;
use App\Models\OrderObservation;
use App\Models\ShipmentMovementObservation;
use App\Models\ShippingBillingEntry;
use App\Models\WarehouseReceipt;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Client\Schema\ToolResult;
use Tests\TestCase;

class McpQuickReportsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_operator_can_run_presets_from_the_site_with_no_mcp_token(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        Http::preventStrayRequests();
        OperationalIssue::factory()->for($store)->create(['title' => 'Store case to review', 'due_date' => today()->subDay()]);
        OperationalIssue::factory()->create(['title' => 'Foreign case to review', 'due_date' => today()->subDay()]);
        app(RecordShipmentWeightDeclaration::class)->handle($store, '3210', '42', ['shipmentId' => 101]);

        $connection = McpConnection::factory()->for($store)->for($operator)->create([
            'account' => 'current', 'credentials' => ['authorization_id' => 'current-auth'],
        ]);
        $other = McpConnection::factory()->for($store)->create([
            'account' => 'other', 'credentials' => ['authorization_id' => 'other-auth'],
        ]);
        config(['mcp-archive.refresh_profiles' => [
            ['connection_id' => $connection->id, 'target' => 'current', 'tool' => 'get_campaign_report'],
            ['connection_id' => $other->id, 'target' => 'other', 'tool' => 'get_flow_report'],
        ]]);

        $this->actingAs($operator)->get(route('mcp-quick-reports.index'))->assertOk()
            ->assertSee(route('mcp-quick-reports.index', 'briefing'))
            ->assertSee(route('mcp-quick-reports.index', 'package-evidence'))
            ->assertSee(route('mcp-quick-reports.index', 'archive-refresh'))
            ->assertDontSee('Store case to review');
        $this->get(route('mcp-quick-reports.index', 'briefing'))->assertOk()
            ->assertSeeText('Store case to review')->assertDontSee('Foreign case to review');
        $this->get(route('mcp-quick-reports.index', 'package-evidence'))->assertOk()
            ->assertSeeText('#3210')->assertSeeText('Declared weight missing');
        $this->get(route('mcp-quick-reports.index', 'archive-refresh'))->assertOk()
            ->assertSeeText('Get campaign report')->assertDontSee('get_flow_report');
        Http::assertNothingSent();
    }

    public function test_recent_orders_show_the_latest_local_status_only_for_the_active_store(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        Http::preventStrayRequests();
        OrderObservation::factory()->for($store)->create([
            'observed_at' => now()->subDay(), 'summary' => ['financial_status' => 'superseded-status'],
        ]);
        OrderObservation::factory()->for($store)->create(['summary' => ['financial_status' => 'paid']]);
        OrderObservation::factory()->create(['order_number' => '9999']);
        $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'recent-orders'))
            ->assertOk()->assertSeeText('#1001')->assertSeeText('paid')
            ->assertDontSee('superseded-status')->assertDontSee('#9999');
        Http::assertNothingSent();
    }

    public function test_weekly_comparison_uses_completed_store_days_and_reports_missing_coverage(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_timezone' => 'Europe/Sofia']);
        $this->travelTo('2026-10-28 22:30:00 UTC');
        Http::preventStrayRequests();
        $day = Carbon::parse('2026-10-28 12:00:00', $store->shopTimezone());
        WarehouseReceipt::factory()->for($store)->create(['created_at' => $day]);
        app(LocalOperationsRollups::class)->refresh($store, $day);
        app(LocalOperationsRollups::class)->refresh($store, today($store->shopTimezone()));

        $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'weekly-trends'))
            ->assertOk()->assertSeeText('2026-10-22 – 2026-10-28')->assertSeeText('2026-10-15 – 2026-10-21')
            ->assertSeeText('1 / 7')->assertSeeText('0 / 7')
            ->assertViewHas('result', fn (array $result): bool => $result['current']['totals']['receipts'] === 1
                && $result['previous']['materialized_days'] === 0);
        Http::assertNothingSent();
    }

    public function test_stalled_shipments_show_only_current_account_checks_in_the_window(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        ShipmentMovementObservation::factory()->forAccount($store)->create([
            'order_number' => '5101', 'classification' => 'no_acceptance_record',
        ]);
        ShipmentMovementObservation::factory()->forAccount($store)->create([
            'order_number' => '5102', 'classification' => 'delivered',
        ]);
        ShipmentMovementObservation::factory()->for($store)->create([
            'order_number' => '5103', 'classification' => 'no_recent_progress',
        ]);
        ShipmentMovementObservation::factory()->forAccount($store)->create([
            'order_number' => '5104', 'classification' => 'no_recent_progress', 'checked_at' => now()->subDays(8),
        ]);

        $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'stalled-shipments'))->assertOk()
            ->assertSeeText('#5101')->assertSeeText('No carrier acceptance recorded')
            ->assertDontSee('#5102')->assertDontSee('#5103')->assertDontSee('#5104')
            ->assertViewHas('result', fn (array $result): bool => $result['shipments_checked'] === 2);
    }

    public function test_billing_discrepancies_show_matched_weights_and_imported_adjustments(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $day = today($store->shopTimezone());
        app(RecordShipmentWeightDeclaration::class)->handle($store, '5201', '42', [
            'shipmentId' => 123, 'trackingNumber' => 'MATCHED-LABEL', 'packageCount' => 1,
            'weight' => ['value' => 500, 'units' => 'grams'],
        ]);
        ShippingBillingEntry::factory()->forAccount($store)->create([
            'order_number' => '5201', 'tracking_number' => 'MATCHED-LABEL', 'posted_at' => $day,
            'weight_evidence' => [
                'actual_weight' => '500', 'actual_weight_unit' => 'grams',
                'billable_weight' => '700', 'billable_weight_unit' => 'grams',
            ],
        ]);
        ShippingBillingEntry::factory()->forAccount($store)->create([
            'order_number' => '5202', 'shipment_id' => '124', 'type' => 'adjustment_credit', 'posted_at' => $day,
        ]);
        ShippingBillingEntry::factory()->for($store)->create([
            'order_number' => '5203', 'type' => 'adjustment_debit', 'posted_at' => $day,
        ]);

        $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'billing-discrepancies'))->assertOk()
            ->assertSeeText('#5201')->assertSeeText('#5202')->assertDontSee('#5203')->assertDontSee('MATCHED-LABEL')
            ->assertViewHas('result', fn (array $result): bool => $result['matched'] === 1
                && collect($result['rows'])->firstWhere('order_number', '5201')['carrier_billable_g'] === 700.0);
    }

    public function test_catalog_changes_show_price_and_availability_for_the_operators_connection(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_store' => 'example']);
        config(['services.shopify.catalog_archive_stores' => 'example']);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        $other = McpConnection::factory()->for($store)->create(['provider' => 'shopify_catalog']);
        $archive = app(ArchiveCatalogSearch::class);
        foreach ([$connection, $other] as $source) {
            foreach ([1000, 1200] as $price) {
                $archive->handle($source, 'search_catalog', [], new ToolResult([], false, ['products' => [[
                    'id' => 'gid://shopify/Product/101', 'title' => $source->is($connection) ? 'Visible catalog item' : 'Private catalog item',
                    'variants' => [[
                        'id' => 'gid://shopify/ProductVariant/201',
                        'price' => ['currency' => 'USD', 'amount' => $price],
                        'availability' => ['available' => $price === 1000],
                    ]],
                ]]]));
            }
        }

        $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'catalog-changes'))->assertOk()
            ->assertSeeText('Visible catalog item')->assertSeeText('1000 → 1200 USD')
            ->assertSeeText('Available → Unavailable')->assertDontSee('Private catalog item');
    }

    public function test_klaviyo_weekly_reports_compare_only_compatible_archives_for_the_operator(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_timezone' => 'UTC']);
        $this->travelTo('2026-10-29 12:00:00 UTC');
        Http::preventStrayRequests();
        $connection = McpConnection::factory()->for($store)->for($operator)->create([
            'provider' => 'klaviyo', 'credentials' => ['authorization_id' => 'current'],
        ]);
        $archive = app(ArchiveKlaviyoResult::class);
        foreach ([['2026-10-15', '2026-10-21', 30], ['2026-10-22', '2026-10-28', 45]] as [$start, $end, $delivered]) {
            $archive->handle($connection, 'get_campaign_report', [
                'timeframe' => ['start' => $start, 'end' => $end], 'timezone' => 'UTC',
                'currency' => 'USD', 'attribution_window' => '7d', 'conversion_metric_id' => 'placed-order',
            ], new ToolResult([], false, ['results' => [[
                'groupings' => ['campaign_id' => 'visible-weekly-campaign'],
                'statistics' => ['recipients' => 50, 'delivered' => $delivered],
            ]]]));
        }

        $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'klaviyo-weekly'))->assertOk()
            ->assertSeeText('visible-weekly-campaign')->assertSeeText('+15')->assertSeeText('50 / 50');
        Http::assertNothingSent();
    }

    public function test_all_four_new_mcp_reports_run_without_arguments(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_presets')]);
        Http::preventStrayRequests();

        foreach (['stalled-shipments-tool', 'billing-discrepancies-tool', 'catalog-changes-tool', 'klaviyo-weekly-tool'] as $name) {
            $this->withToken('ops_presets')->postJson('/mcp/ops', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name],
            ])->assertOk()->assertJsonPath('result.isError', false);
        }
        Http::assertNothingSent();
    }

    public function test_quick_reports_require_an_operator_and_reject_unlisted_tools(): void
    {
        $url = route('mcp-quick-reports.index', 'briefing');
        $this->get($url)->assertRedirect(route('login'));

        [$viewer] = $this->userWithStore();
        $this->actingAs($viewer)->get($url)->assertForbidden();

        [$operator] = $this->userWithStore(true);
        $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'update-issue-tool'))->assertNotFound();
    }
}
