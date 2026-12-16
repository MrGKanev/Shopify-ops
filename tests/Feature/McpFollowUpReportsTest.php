<?php

namespace Tests\Feature;

use App\Integrations\Mcp\ArchiveCatalogSearch;
use App\Integrations\Mcp\ArchiveKlaviyoResult;
use App\Models\McpAccessToken;
use App\Models\McpConnection;
use App\Models\OperationalIssue;
use App\Models\ShipmentMovementObservation;
use App\Models\ShippingBillingEntry;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Client\Schema\ToolResult;
use Tests\TestCase;

class McpFollowUpReportsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_duplicate_report_preserves_charge_and_refund_evidence_separately(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $date = today($store->shopTimezone())->toDateString();
        ShipmentMovementObservation::factory()->forAccount($store)->count(2)->create(['order_number' => '6101']);
        ShipmentMovementObservation::factory()->forAccount($store)->create(['order_number' => '6101', 'classification' => 'voided']);
        ShippingBillingEntry::factory()->forAccount($store)->count(2)->create(['order_number' => '6102', 'posted_at' => $date, 'amount' => '10']);
        ShippingBillingEntry::factory()->forAccount($store)->create(['order_number' => '6102', 'posted_at' => $date, 'type' => 'label_refund', 'amount' => '10']);
        ShippingBillingEntry::factory()->for($store)->count(2)->create(['order_number' => '6103', 'posted_at' => $date]);

        $response = $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'duplicate-shipment-charges'))
            ->assertOk()->assertSeeText('#6101')->assertSeeText('#6102')->assertDontSee('#6103');
        $rows = $response->viewData('result')['rows'];
        $this->assertSame(2, $rows[0]['active_label_count']);
        $this->assertSame(1, $rows[1]['duplicate_charged_shipments']);
        $this->assertSame('10.000000', $rows[1]['billing_groups'][0]['refunds']);
    }

    public function test_voided_label_review_excludes_credited_and_recent_voids(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_timezone' => 'UTC']);
        $this->travelTo('2026-10-29 12:00:00 UTC');
        foreach (['6201' => 15, '6202' => 15, '6203' => 2] as $number => $days) {
            ShipmentMovementObservation::factory()->forAccount($store)->create([
                'order_number' => (string) $number, 'shipment_id' => (string) $number, 'classification' => 'voided', 'checked_at' => now()->subDays($days),
            ]);
            ShippingBillingEntry::factory()->forAccount($store)->create([
                'order_number' => (string) $number, 'shipment_id' => (string) $number, 'posted_at' => '2026-10-01', 'amount' => '10',
            ]);
        }
        ShippingBillingEntry::factory()->forAccount($store)->create([
            'order_number' => '6202', 'shipment_id' => '6202', 'posted_at' => '2026-10-28', 'type' => 'label_refund', 'amount' => '10',
        ]);

        $response = $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'voided-labels-without-credit'))
            ->assertOk()->assertSeeText('#6201')->assertDontSee('#6202')->assertDontSee('#6203');
        $this->assertSame('no_credit_after_review_window', $response->viewData('result')['rows'][0]['basis']);
    }

    public function test_voided_label_review_respects_configured_due_date_and_net_credit(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_timezone' => 'UTC']);
        $this->travelTo('2026-10-29 12:00:00 UTC');

        foreach (['6211' => '2026-10-28', '6212' => '2026-10-30'] as $shipment => $due) {
            ShipmentMovementObservation::factory()->forAccount($store)->create([
                'order_number' => (string) $shipment, 'shipment_id' => (string) $shipment,
                'classification' => 'voided', 'checked_at' => now()->subDays(2),
            ]);
            $charge = ShippingBillingEntry::factory()->forAccount($store)->create([
                'order_number' => (string) $shipment, 'shipment_id' => (string) $shipment,
                'posted_at' => '2026-10-01', 'amount' => '10', 'expected_refund' => '10', 'refund_due_at' => $due,
            ]);
            foreach (['label_refund' => '10', 'label_refund_reversal' => '3'] as $type => $amount) {
                ShippingBillingEntry::factory()->forAccount($store)->create([
                    'order_number' => $charge->order_number, 'shipment_id' => $charge->shipment_id,
                    'posted_at' => '2026-10-28', 'type' => $type, 'amount' => $amount,
                ]);
            }
        }

        $response = $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'voided-labels-without-credit'))->assertOk()
            ->assertSeeText('#6211')->assertDontSee('#6212');
        $rows = $response->viewData('result')['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame('configured_refund_overdue', $rows[0]['basis']);
        $this->assertSame('7.000000', $rows[0]['net_label_refund']);
        $this->assertSame('3.000000', $rows[0]['outstanding_refund']);
    }

    public function test_post_push_report_lists_changed_fields_without_address_values(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        OperationalIssue::factory()->for($store)->create(['source_tool' => 'order_changed_after_push', 'payload' => [
            'order_number' => '#6301', 'diff' => [
                'shipTo.street1' => ['shopify' => 'Private Street 12', 'shipstation' => 'Private Street 10'],
                'items' => ['shopify' => [['key' => 'item-1', 'quantity' => 3]], 'shipstation' => [['key' => 'item-1', 'quantity' => 1]]],
            ],
        ]]);
        ShipmentMovementObservation::factory()->forAccount($store)->create(['order_number' => '6301', 'shipment_id' => '6309']);
        OperationalIssue::factory()->for($store)->create(['source_tool' => 'order_changed_after_push', 'status' => 'resolved', 'payload' => ['order_number' => '6302']]);
        $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'post-push-changes'))
            ->assertOk()->assertSeeText('Quantities')->assertSeeText('Shipping address')->assertSeeText('6309')
            ->assertDontSee('Private Street')->assertDontSee('#6302');
    }

    public function test_carrier_report_uses_actual_medians_with_independent_sample_sizes(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        foreach ([2, 6, 8] as $scanHours) {
            $created = now()->subDays(3);
            $accepted = $created->copy()->addHours(10);
            ShipmentMovementObservation::factory()->forAccount($store)->create([
                'carrier' => 'ups', 'service_code' => 'ground', 'label_created_at' => $created,
                'first_scan_at' => $created->copy()->addHours($scanHours), 'carrier_acceptance_at' => $accepted,
                'delivered_at' => $scanHours < 8 ? $accepted->copy()->addHours($scanHours * 10) : null,
            ]);
        }
        ShipmentMovementObservation::factory()->for($store)->create(['carrier' => 'outside-account']);
        $response = $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'carrier-service-delays'))->assertOk()
            ->assertSeeText('ground')->assertDontSee('outside-account');
        $this->assertEquals([
            ['carrier' => 'ups', 'service_code' => 'ground', 'checks' => 3, 'scan_samples' => 3, 'median_scan_hours' => 6,
                'delivery_samples' => 2, 'median_delivery_hours' => 40],
        ], $response->viewData('result')['rows']);
    }

    public function test_klaviyo_report_gaps_distinguish_missing_and_incompatible_windows(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_timezone' => 'UTC']);
        $this->travelTo('2026-10-29 12:00:00 UTC');
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'klaviyo', 'credentials' => ['authorization_id' => 'current']]);
        $archive = app(ArchiveKlaviyoResult::class);
        foreach ([
            [['missing-current', 'different-currency'], '2026-10-15', '2026-10-21', 'USD'],
            [['different-currency'], '2026-10-22', '2026-10-28', 'EUR'],
        ] as [$ids, $start, $end, $currency]) {
            $archive->handle($connection, 'get_campaign_report', [
                'timeframe' => ['start' => $start, 'end' => $end], 'timezone' => 'UTC', 'currency' => $currency,
                'attribution_window' => '7d', 'conversion_metric_id' => 'placed-order',
            ], new ToolResult([], false, ['results' => array_map(fn (string $id): array => [
                'groupings' => ['campaign_id' => $id], 'statistics' => ['delivered' => 20],
            ], $ids)]));
        }

        $response = $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'klaviyo-report-gaps'))->assertOk()
            ->assertSeeText('Missing current period')->assertSeeText('Incompatible scope');
        $this->assertEquals([
            'different-currency' => 'incompatible_scope', 'missing-current' => 'missing_current_period',
        ], array_column($response->viewData('result')['rows'], 'status', 'id'));
    }

    public function test_catalog_compares_explicit_markets_without_comparing_different_currencies(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_store' => 'example']);
        config(['services.shopify.catalog_archive_stores' => 'example']);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        $archive = app(ArchiveCatalogSearch::class);
        foreach ([['US', 'USD', 1000, true], ['CA', 'USD', 1200, false], ['GB', 'GBP', 700, true]] as [$country, $currency, $amount, $available]) {
            $archive->handle($connection, 'search_catalog', ['catalog' => ['context' => ['address_country' => $country, 'language' => 'en']]], new ToolResult([], false, [
                'products' => [[
                    'id' => 'gid://shopify/Product/101', 'title' => 'Market test item',
                    'variants' => [
                        ['id' => 'gid://shopify/ProductVariant/201', 'price' => ['currency' => $currency, 'amount' => $amount], 'availability' => ['available' => $available]],
                        ['id' => 'gid://shopify/ProductVariant/202', 'price' => ['currency' => $currency, 'amount' => $currency === 'USD' ? 1000 : 800]],
                    ],
                ]],
            ]));
        }

        $response = $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'catalog-market-differences'))->assertOk()
            ->assertSeeText('Market test item')->assertSeeText('1200 USD')->assertDontSee('ProductVariant/202');
        $rows = $response->viewData('result')['rows'];
        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]['sellability_differs']);
        $this->assertTrue($rows[0]['price_differs']);
    }

    public function test_new_mcp_reports_run_without_arguments_or_provider_requests(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_follow_up')]);
        Http::preventStrayRequests();
        foreach (['duplicate-shipment-charges-tool', 'voided-labels-without-credit-tool', 'post-push-changes-tool',
            'carrier-service-delays-tool', 'klaviyo-report-gaps-tool', 'catalog-market-differences-tool'] as $name) {
            $this->withToken('ops_follow_up')->postJson('/mcp/ops', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name],
            ])->assertOk()->assertJsonPath('result.isError', false);
        }
        Http::assertNothingSent();
    }
}
