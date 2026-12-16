<?php

namespace Tests\Feature;

use App\Application\Operations\RaiseOperationalIssue;
use App\Application\Reports\RecordShipmentWeightDeclaration;
use App\Models\CarrierClaimPayment;
use App\Models\McpAccessToken;
use App\Models\McpConnection;
use App\Models\McpKlaviyoObservation;
use App\Models\OperationalIssue;
use App\Models\PackageMeasurement;
use App\Models\PackingSession;
use App\Models\ShipmentMovementObservation;
use App\Models\ShippingBillingEntry;
use App\Models\WarehouseReceipt;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OperationsReviewTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_results_count_resolution_cycles_and_exact_received_payments_by_currency(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $issue = OperationalIssue::factory()->for($store)->create(['first_seen_at' => now()->subHours(2), 'opened_at' => now()->subHours(2)]);
        app(RaiseOperationalIssue::class)->resolve($issue);
        $this->travel(1)->hour();
        app(RaiseOperationalIssue::class)->update($issue, ['status' => 'open']);
        $this->travel(3)->hours();
        app(RaiseOperationalIssue::class)->resolve($issue->fresh());
        CarrierClaimPayment::factory()->for($store)->create(['amount' => '0.100001', 'currency' => 'USD', 'received_on' => '2026-10-28']);
        CarrierClaimPayment::factory()->for($store)->create(['amount' => '0.200002', 'currency' => 'USD', 'received_on' => '2026-10-28']);
        CarrierClaimPayment::factory()->for($store)->create(['amount' => '5.000000', 'currency' => 'EUR', 'received_on' => '2026-10-28']);
        CarrierClaimPayment::factory()->for($store)->create(['amount' => '100', 'currency' => 'USD', 'received_on' => '2026-10-27']);
        CarrierClaimPayment::factory()->create(['amount' => '999', 'currency' => 'USD', 'received_on' => '2026-10-28']);

        $this->actingAs($operator)->get(route('operations.review', ['start_date' => '2026-10-28', 'end_date' => '2026-10-28']))
            ->assertOk()->assertViewHas('resolvedCount', 2)->assertViewHas('resolvedIssues', 1)->assertViewHas('reopenedCount', 1)
            ->assertViewHas('averageHours', 2.5)->assertSeeText('0.300003')->assertSeeText('5.000000')->assertDontSeeText('999.000000');
    }

    public function test_legacy_cases_without_a_recorded_cycle_start_do_not_invent_resolution_times(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $issue = OperationalIssue::factory()->for($store)->create(['opened_at' => null, 'first_seen_at' => now()->subDays(30)]);
        app(RaiseOperationalIssue::class)->resolve($issue);

        $this->actingAs($operator)->get(route('operations.review'))->assertOk()->assertViewHas('resolvedCount', 1)->assertViewHas('averageHours', null);
    }

    public function test_weekly_overview_reads_local_coverage_and_keeps_klaviyo_scopes_and_authorizations_separate(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $this->travelTo('2026-10-28 12:00:00 UTC');
        Http::preventStrayRequests();
        ShipmentMovementObservation::factory()->for($store)->create([
            'account_fingerprint' => ShipmentMovementObservation::accountFingerprint($store),
            'checked_at' => now(), 'classification' => 'carrier_exception', 'carrier' => 'ups',
        ]);
        ShipmentMovementObservation::factory()->create(['checked_at' => now(), 'classification' => 'carrier_exception', 'carrier' => 'foreign-carrier']);
        $session = PackingSession::factory()->for($store)->create(['order_number' => '#1001']);
        PackageMeasurement::factory()->create(['packing_session_id' => $session->id, 'label_tracking_hash' => PackageMeasurement::trackingHash('TRACK-1')]);
        app(RecordShipmentWeightDeclaration::class)->handle($store, '1001', '42', [
            'shipmentId' => 123, 'trackingNumber' => 'TRACK-1', 'packageCount' => 1,
            'weight' => ['value' => 650, 'units' => 'grams'],
        ]);
        ShippingBillingEntry::factory()->forAccount($store)->create([
            'tracking_number' => 'TRACK-1', 'weight_evidence' => [
                'actual_weight' => '510', 'actual_weight_unit' => 'grams', 'billable_weight' => '700', 'billable_weight_unit' => 'grams',
            ],
        ]);
        app(RecordShipmentWeightDeclaration::class)->handle($store, '1002', '43', [
            'shipmentId' => 124, 'trackingNumber' => 'UNMATCHED-LABEL',
        ]);
        WarehouseReceipt::factory()->for($store)->create();
        WarehouseReceipt::factory()->create();
        $connection = McpConnection::factory()->for($store)->for($operator)->create([
            'provider' => 'klaviyo', 'credentials' => ['authorization_id' => 'current'],
        ]);
        foreach ([['current', 'USD', 'campaign-us'], ['current', 'EUR', 'campaign-eu'], ['retired', 'USD', 'hidden-campaign']] as [$authorization, $currency, $campaign]) {
            McpKlaviyoObservation::query()->create([
                'mcp_connection_id' => $connection->id, 'authorization_id' => $authorization, 'tool' => 'get_campaign_report',
                'scope_hash' => hash('sha256', $currency), 'version_hash' => hash('sha256', $campaign),
                'observed_at' => now(), 'first_observed_at' => now(),
                'summary' => ['context' => ['currency' => $currency], 'rows' => [[
                    'groupings' => ['campaign_id' => $campaign], 'statistics' => ['delivered' => 20],
                ]]],
            ]);
        }

        $response = $this->actingAs($operator)->get(route('operations.review'))->assertOk()
            ->assertViewHas('start', '2026-10-22')->assertSeeText('campaign-us')->assertSeeText('campaign-eu')
            ->assertDontSee('hidden-campaign')->assertDontSee('foreign-carrier');
        $overview = $response->viewData('localOverview');
        $this->assertSame(1, $overview['shipmentChecks']);
        $this->assertSame(1, $overview['shipmentExceptions']);
        $this->assertSame(1, $overview['packaging']['compared']);
        $this->assertSame(1, $overview['packaging']['different']);
        $this->assertSame(1, $overview['packaging']['actual_different']);
        $this->assertSame(1, $overview['packaging']['billable_different']);
        $this->assertSame(1, $overview['returns']['receipts']);
        $this->assertCount(2, $overview['klaviyo']['reports']);
        OperationalIssue::factory()->for($store)->create([
            'source_tool' => 'shipment_movement', 'payload' => ['tracking_number' => 'do-not-serialize-case-payload'],
        ]);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_overview')]);
        $call = fn (array $arguments) => $this->withToken('ops_overview')->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'local-operations-overview-tool', 'arguments' => $arguments],
        ]);
        $mcp = $call([])->assertOk()->assertJsonPath('result.isError', false)
            ->assertDontSee('do-not-serialize-case-payload')->assertDontSee('hidden-campaign')->assertDontSee('foreign-carrier');
        $data = json_decode($mcp->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('2026-10-22', $data['window']['start_date']);
        $this->assertSame('local_records_only', $data['source_coverage']);
        $this->assertSame($overview['shipmentChecks'], $data['shipments']['latest_checks_in_window']);
        $this->assertSame($overview['packaging']['compared'], $data['packaging']['compared']);
        $this->assertSame(['package_count_unverified' => 1, 'declared_weight_missing' => 1, 'no_matching_billing_record' => 1],
            $data['packaging']['evidence_gap_counts']);
        $this->assertSame('1002', $data['packaging']['evidence_gap_examples'][0]['order_number']);
        $mcp->assertDontSee('UNMATCHED-LABEL');
        $this->assertSame($overview['returns']['receipts'], $data['returns']['receipts']);
        $this->assertCount(2, $data['klaviyo']['reports']);
        $call(['start_date' => '2026-01-01'])->assertOk()->assertJsonPath('result.isError', true);
        Http::assertNothingSent();
    }

    public function test_review_rejects_invalid_dates_and_viewer_access(): void
    {
        [$operator] = $this->userWithStore(true);
        $this->actingAs($operator)->get(route('operations.review', ['start_date' => 'bad']))->assertSessionHasErrors('start_date');
        [$viewer] = $this->userWithStore();
        $this->actingAs($viewer)->get(route('operations.review'))->assertForbidden();
    }
}
