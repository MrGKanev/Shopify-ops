<?php

namespace Tests\Feature;

use App\Application\Reports\LocalOperationsRollups;
use App\Application\Reports\QueuedReportRunner;
use App\Application\Reports\RecordShipmentWeightDeclaration;
use App\Application\Reports\ReportResult;
use App\Application\Reports\RunFulfillmentSlaReport;
use App\Integrations\Mcp\ArchiveKlaviyoResult;
use App\Models\McpAccessToken;
use App\Models\McpConnection;
use App\Models\OperationalIssue;
use App\Models\PackageMeasurement;
use App\Models\PackingSession;
use App\Models\ShipmentMovementObservation;
use App\Models\ShippingBillingEntry;
use App\Models\WarehouseReceipt;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Client\Schema\ToolResult;
use Tests\TestCase;

class LocalOperationsTrendsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_late_billing_refresh_counts_distinct_store_days_toward_the_backfill_limit(): void
    {
        [, $store] = $this->userWithStore(true, ['shopify_timezone' => 'Europe/Sofia']);
        $labels = app(RecordShipmentWeightDeclaration::class);
        $shipment = ['packageCount' => 1, 'weight' => ['value' => 650, 'units' => 'grams']];

        for ($offset = 0; $offset < 32; $offset++) {
            $this->travelTo(Carbon::parse('2026-10-24 21:00:00 UTC')->addSeconds($offset));
            $labels->handle($store, '1001', '42', [...$shipment, 'shipmentId' => 100 + $offset]);
        }
        $this->travelTo('2026-10-25 22:00:00 UTC');
        $labels->handle($store, '1001', '42', [...$shipment, 'shipmentId' => 200]);

        $this->travelTo('2026-11-20 12:00:00 UTC');
        foreach ([...range(100, 131), 200] as $shipmentId) {
            ShippingBillingEntry::factory()->forAccount($store)->create(['shipment_id' => (string) $shipmentId]);
        }

        $this->artisan('ops:refresh-local-rollups', ['--store' => $store->id])
            ->expectsOutput('Refreshed 16 store-day rollups.')->assertSuccessful();

        $daily = app(LocalOperationsRollups::class)->window(
            $store, Carbon::parse('2026-10-25', $store->shopTimezone()), Carbon::parse('2026-10-26', $store->shopTimezone()),
        )['daily'];
        $this->assertSame(['2026-10-25', '2026-10-26'], array_column($daily, 'day'));
        $this->assertSame([32, 1], array_column($daily, 'weight_declared'));
    }

    public function test_scheduled_refresh_rebuilds_an_old_delivery_day_for_the_current_account(): void
    {
        [, $store] = $this->userWithStore(true, ['shopify_timezone' => 'Europe/Sofia']);
        $this->travelTo('2026-11-20 12:00:00 UTC');
        $day = Carbon::parse('2026-10-25', $store->shopTimezone());
        $rollups = app(LocalOperationsRollups::class);
        $rollups->refresh($store, $day);
        ShipmentMovementObservation::factory()->for($store)->create([
            'account_fingerprint' => ShipmentMovementObservation::accountFingerprint($store),
            'carrier' => 'ups', 'delivered_at' => '2026-10-24 21:00:00', 'checked_at' => now(),
        ]);
        ShipmentMovementObservation::factory()->for($store)->create([
            'account_fingerprint' => str_repeat('a', 64),
            'carrier' => 'fedex', 'delivered_at' => '2026-10-15 12:00:00', 'checked_at' => now(),
        ]);

        $this->artisan('ops:refresh-local-rollups', ['--store' => $store->id])
            ->expectsOutput('Refreshed 15 store-day rollups.')->assertSuccessful();

        $window = $rollups->window($store, $day->copy()->subDay(), $day);
        $this->assertSame([['carrier' => 'ups', 'count' => 1]], $window['daily'][0]['observed_deliveries']);
        $this->assertSame([[
            'week_start' => '2026-10-19', 'days_in_window' => 2, 'materialized_days' => 1,
            'days_with_local_shipment_checks' => 0, 'days_with_delivery_breakdown' => 1,
            'shipment_checks' => 0, 'shipment_exceptions' => 0, 'observed_deliveries' => 1,
        ]], $window['weekly_shipments']);
    }

    public function test_optional_rollup_retention_can_be_previewed_before_pruning(): void
    {
        [, $store] = $this->userWithStore(true);
        $this->travelTo('2026-10-25 12:00:00 UTC');
        $rollups = app(LocalOperationsRollups::class);
        $expired = Carbon::parse('2026-09-01');
        $recent = Carbon::parse('2026-10-01');
        $rollups->refresh($store, $expired);
        $rollups->refresh($store, $recent);

        $this->artisan('mcp:refresh-archive --prune')->assertSuccessful();
        $this->assertDatabaseCount('local_operations_daily_rollups', 2);

        config(['mcp-archive.daily_rollup_retention_days' => 30]);
        $this->artisan('mcp:refresh-archive --preview-retention')
            ->expectsOutput('local_operations_daily_rollups: 1 directly eligible')->assertSuccessful();
        $this->assertDatabaseCount('local_operations_daily_rollups', 2);
        $this->artisan('mcp:refresh-archive --prune')->assertSuccessful();
        $this->assertSame(['2026-10-01'], array_column($rollups->window($store, $expired, $recent)['daily'], 'day'));
    }

    public function test_period_report_rebuilds_old_weight_cohorts_and_compares_only_compatible_klaviyo_reports(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $timezone = $store->shopTimezone();
        $this->travelTo('2026-10-01 12:00:00 UTC');
        $session = PackingSession::factory()->for($store)->create(['order_number' => '#1001']);
        PackageMeasurement::factory()->create(['packing_session_id' => $session->id, 'label_tracking_hash' => PackageMeasurement::trackingHash('TRACK-1')]);
        $labels = app(RecordShipmentWeightDeclaration::class);
        $shipment = ['shipmentId' => 123, 'trackingNumber' => 'TRACK-1', 'packageCount' => 1, 'weight' => ['value' => 650, 'units' => 'grams']];
        $labels->handle($store, '1001', '42', $shipment);
        ShipmentMovementObservation::factory()->for($store)->create([
            'account_fingerprint' => ShipmentMovementObservation::accountFingerprint($store),
            'identity' => hash('sha256', 'shipment-1'), 'carrier' => 'ups', 'delivered_at' => now()->subDay(),
        ]);
        $run = app(QueuedReportRunner::class)->createRun(
            $store, 'fulfillment_sla', RunFulfillmentSlaReport::class,
            ['2026-09-20', '2026-09-30', 2], '2026-09-20', '2026-09-30',
        );
        $run->storeResult(new ReportResult(
            rows: [['order_number' => '#1001']], scanned: 5, truncated: true, params: ['threshold' => 2],
        ));
        DB::table('shipment_daily_checks')->insert([
            'store_id' => $store->id, 'account_fingerprint' => ShipmentMovementObservation::accountFingerprint($store),
            'identity' => hash('sha256', 'shipment-1'), 'day' => '2026-10-01', 'timezone' => $timezone,
            'classification' => 'carrier_exception', 'checked_at' => now(),
        ]);
        WarehouseReceipt::factory()->for($store)->create();
        OperationalIssue::factory()->for($store)->create(['source_tool' => 'warehouse_receipt_comparison', 'first_seen_at' => now()]);
        WarehouseReceipt::factory()->create();
        $this->artisan('ops:refresh-local-rollups', ['--store' => $store->id, '--start' => '2026-09-30', '--end' => '2026-10-01'])->assertSuccessful();
        $day = Carbon::parse('2026-10-01', $timezone);
        $before = app(LocalOperationsRollups::class)->window($store, $day, $day);
        $this->assertSame(['no_matching_billing_record' => 1], (array) $before['weight_evidence_gap_counts']);

        $this->travelTo('2026-10-25 12:00:00 UTC');
        $labels->handle($store, '1001', '42', $shipment);
        ShippingBillingEntry::factory()->forAccount($store)->create([
            'tracking_number' => 'TRACK-1',
            'weight_evidence' => ['actual_weight' => '500', 'actual_weight_unit' => 'grams', 'billable_weight' => '750', 'billable_weight_unit' => 'grams'],
        ]);
        $this->artisan('ops:refresh-local-rollups', ['--store' => $store->id])->assertSuccessful();
        $connection = McpConnection::factory()->for($store)->for($operator)->create([
            'provider' => 'klaviyo', 'credentials' => ['authorization_id' => 'current'],
        ]);
        $archive = app(ArchiveKlaviyoResult::class);
        foreach ([
            ['2026-09-29', 'EUR', 100, '7d'],
            ['2026-09-30', 'USD', 10, '7d'],
            ['2026-10-01', 'USD', 15, '7d'],
            ['2026-10-01', 'USD', 99, '1d'],
        ] as [$date, $currency, $delivered, $attribution]) {
            $day = Carbon::parse($date, $timezone);
            $archive->handle($connection, 'get_campaign_report', [
                'timeframe' => ['start' => $day->copy()->startOfDay()->toIso8601String(), 'end' => $day->copy()->endOfDay()->toIso8601String()],
                'timezone' => $timezone, 'currency' => $currency,
                'attribution_window' => $attribution, 'conversion_metric_id' => 'placed-order',
            ], new ToolResult([], false, ['results' => [[
                'groupings' => ['campaign_id' => 'campaign-one', 'send_channel' => 'email'],
                'statistics' => ['delivered' => $delivered],
            ]]]));
        }

        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_trends')]);
        Http::preventStrayRequests();
        $response = $this->withToken('ops_trends')->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'local-operations-trends-tool', 'arguments' => ['start_date' => '2026-10-01', 'end_date' => '2026-10-01']],
        ])->assertOk()->assertJsonPath('result.isError', false);
        $data = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $data['current']['totals']['shipment_checks']);
        $this->assertSame([['carrier' => 'ups', 'status' => 'carrier_exception', 'count' => 1]], $data['current']['daily'][0]['shipment_statuses']);
        $this->assertSame([
            'threshold_days' => 2, 'cohort_start' => '2026-09-20', 'cohort_end' => '2026-09-30',
            'orders_scanned' => 5, 'orders_at_or_over_threshold' => 1, 'truncated' => true,
        ], $data['current']['daily'][0]['fulfillment_sla']);
        $this->assertNull($data['previous']['daily'][0]['fulfillment_sla']);
        $this->assertSame([['carrier' => 'ups', 'count' => 1]], $data['previous']['daily'][0]['observed_deliveries']);
        $this->assertSame([], $data['current']['daily'][0]['observed_deliveries']);
        $this->assertSame(1, $data['current']['totals']['weight_declared']);
        $this->assertSame(1, $data['current']['totals']['carrier_billable_different']);
        $this->assertSame([], $data['current']['weight_evidence_gap_counts']);
        $this->assertSame(1, $data['current']['days_with_weight_gap_breakdown']);
        $this->assertSame(1, $data['current']['totals']['receipts']);
        $this->assertSame(1, $data['return_count_changes']['return_cases_opened']);
        $this->assertNull($data['rates']['shipment_exceptions']['previous']['fraction']);
        $this->assertCount(1, $data['klaviyo']['comparisons']);
        $this->assertSame(['current' => 15, 'previous' => 10, 'change' => 5], $data['klaviyo']['comparisons'][0]['groups'][0]['metrics']['delivered']);
        Http::assertNothingSent();
    }
}
