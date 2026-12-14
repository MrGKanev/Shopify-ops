<?php

namespace Tests\Feature;

use App\Application\Exports\CsvExporter;
use App\Application\Reports\ImportShippingBilling;
use App\Application\Reports\ReconcilePackageWeights;
use App\Application\Reports\RecordShipmentWeightDeclaration;
use App\Models\McpAccessToken;
use App\Models\PackageMeasurement;
use App\Models\PackingSession;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PackageWeightReconciliationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_billing_weights_can_enrich_a_legacy_import_without_changing_transaction_identity(): void
    {
        $store = Store::factory()->create(['store_number' => '12']);
        $import = app(ImportShippingBilling::class);
        $row = array_combine(ImportShippingBilling::HEADERS, [
            '12', 'tx-1', '123', '42', '#1001', 'TRACK-1', 'label_charge', '10.10', 'USD', '2026-10-01', 'ups', '', '', '', '',
        ]);
        $importRow = function (array $data) use ($store, $import): array {
            $csv = app(CsvExporter::class)->content(array_keys($data), [array_values($data)]);

            return $import->handle($store, $import->parse(UploadedFile::fake()->createWithContent('billing.csv', $csv), $store),
                'account-1', 'Statement 1', hash('sha256', $csv));
        };

        $this->assertSame(['created' => 1, 'duplicates' => 0], $importRow($row));
        $weighted = [...$row, 'actual_weight' => '16', 'actual_weight_unit' => 'ounces',
            'billable_weight' => '1.2', 'billable_weight_unit' => 'kilograms', 'label_package_count' => '1'];
        $this->assertSame(['created' => 0, 'duplicates' => 1], $importRow($weighted));
        $entry = $store->shippingBillingEntries()->sole();
        $this->assertSame('16.000000', $entry->weight_evidence['actual_weight']);
        $this->assertSame('1.200000', $entry->weight_evidence['billable_weight']);
        $this->assertSame(['created' => 0, 'duplicates' => 1], $importRow($row));
        $this->expectException(ValidationException::class);
        $importRow([...$weighted, 'actual_weight' => '18']);
    }

    public function test_only_confirmed_single_package_links_return_measurements_and_separate_billing_weights(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['store_number' => '12']);
        $session = PackingSession::factory()->for($store)->create(['order_number' => '#1001']);
        $foreign = PackingSession::factory()->create(['order_number' => '#1001']);
        $trackingHash = PackageMeasurement::trackingHash('TRACK-1');
        PackageMeasurement::factory()->create(['packing_session_id' => $session->id, 'label_tracking_hash' => $trackingHash]);
        PackageMeasurement::factory()->create(['packing_session_id' => $foreign->id, 'label_tracking_hash' => $trackingHash, 'weight_g' => 9000]);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_weight')]);

        app(RecordShipmentWeightDeclaration::class)->handle($store, '#1001', '42', [
            'shipmentId' => 123, 'trackingNumber' => 'TRACK-1', 'carrierCode' => 'ups', 'weight' => ['value' => '0.6', 'units' => 'kilograms'],
        ]);

        Http::preventStrayRequests();
        $read = function (): array {
            $response = $this->withToken('ops_weight')->postJson('/mcp/ops', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => 'package-weight-reconciliation-tool', 'arguments' => ['order_number' => '#1001']],
            ])->assertOk()->assertJsonPath('result.isError', false)->assertDontSee('TRACK-1');

            return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR)['shipments'][0];
        };
        $this->assertSame('package_count_unverified', $read()['link_status']);

        ShippingBillingEntry::factory()->forAccount($store)->create([
            'tracking_number' => 'TRACK-1', 'carrier' => 'ups',
            'weight_evidence' => ['actual_weight' => '0.55', 'actual_weight_unit' => 'kilograms',
                'billable_weight' => '1000', 'billable_weight_unit' => 'grams', 'label_package_count' => '1'],
        ]);
        $row = $read();
        $this->assertSame('package_linked', $row['link_status']);
        $this->assertSame(500, $row['measured']['weight_g']);
        $this->assertEquals(600, $row['declared']['grams']);
        $this->assertEquals(100, $row['declared_minus_measured_g']);
        $this->assertEquals(550, $row['billing'][0]['actual']['grams']);
        $this->assertEquals(1000, $row['billing'][0]['billable']['grams']);
        $this->assertEquals(50, $row['billing'][0]['actual_minus_measured_g']);
        $this->assertEquals(450, $row['billing'][0]['billable_minus_actual_g']);

        PackageMeasurement::factory()->create(['packing_session_id' => $session->id, 'label_tracking_hash' => $trackingHash, 'package_number' => 2]);
        $row = $read();
        $this->assertSame('ambiguous_package', $row['link_status']);
        $this->assertNull($row['measured']);
        $this->assertNull($row['declared_minus_measured_g']);
        Http::assertNothingSent();
    }

    public function test_evidence_queue_filters_and_recalculates_package_gaps_from_local_records(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $session = PackingSession::factory()->for($store)->create(['order_number' => '#1001']);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_weight_queue')]);
        $recorder = app(RecordShipmentWeightDeclaration::class);
        $recorder->handle($store, '1001', '42', [
            'shipmentId' => 123, 'trackingNumber' => 'TRACK-1', 'packageCount' => 1,
            'weight' => ['value' => 600, 'units' => 'grams'],
        ]);

        Http::preventStrayRequests();
        $call = function (string $reason): array {
            $response = $this->withToken('ops_weight_queue')->postJson('/mcp/ops', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => 'package-evidence-queue-tool', 'arguments' => ['reason' => $reason]],
            ])->assertOk()->assertJsonPath('result.isError', false)->assertDontSee('TRACK-1');

            return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR)['rows'];
        };

        $rows = $call('measurement_missing');
        $this->assertSame(['measurement_missing', 'no_matching_billing_record'], $rows[0]['reasons']);
        $this->assertSame([route('packing.show', $session, absolute: false)], $rows[0]['packing_candidates']);
        $hash = PackageMeasurement::trackingHash('TRACK-1');
        PackageMeasurement::factory()->create(['packing_session_id' => $session->id, 'label_tracking_hash' => $hash]);
        $this->assertSame([], $call('measurement_missing'));
        $this->assertCount(1, $call('no_matching_billing_record'));
        $bill = ShippingBillingEntry::factory()->forAccount($store)->create(['tracking_number' => 'TRACK-1']);
        $this->assertSame([], $call('no_matching_billing_record'));
        PackageMeasurement::factory()->create(['packing_session_id' => $session->id, 'label_tracking_hash' => $hash, 'package_number' => 2]);
        $rows = $call('ambiguous_package');
        $this->assertSame($bill->id, $rows[0]['billing_records'][0]['entry_id']);
        $this->assertSame(['ambiguous_package', 'carrier_actual_weight_missing', 'carrier_billable_weight_missing'], $rows[0]['reasons']);
        $this->actingAs($operator)->get($rows[0]['billing_records'][0]['path'])->assertOk()->assertSeeText($bill->transaction_id);
        Http::assertNothingSent();
    }

    public function test_evidence_queue_cursor_advances_across_empty_filtered_pages(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_weight_cursor')]);
        $recorder = app(RecordShipmentWeightDeclaration::class);
        $recorder->handle($store, '1001', '42', ['shipmentId' => 100, 'trackingNumber' => 'OLDER']);
        foreach (range(101, 115) as $shipmentId) {
            $recorder->handle($store, '1001', '42', ['shipmentId' => $shipmentId]);
        }
        $call = function (array $arguments): array {
            $response = $this->withToken('ops_weight_cursor')->postJson('/mcp/ops', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => 'package-evidence-queue-tool', 'arguments' => ['reason' => 'package_count_unverified', ...$arguments]],
            ])->assertOk()->assertJsonPath('result.isError', false);

            return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        };

        $page = $call([]);
        $this->assertSame([], $page['rows']);
        $this->assertSame(15, $page['examined']);
        $this->assertIsInt($page['next_before_id']);
        $next = $call(['before_id' => $page['next_before_id']]);
        $this->assertSame(['100'], array_column($next['rows'], 'shipment_id'));
        $this->assertNull($next['next_before_id']);
    }

    public function test_operator_confirms_and_corrects_single_package_links_with_audited_previews(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $session = PackingSession::factory()->for($store)->create(['order_number' => '#1001']);
        $first = PackageMeasurement::factory()->create(['packing_session_id' => $session->id]);
        $replacement = PackageMeasurement::factory()->create(['packing_session_id' => $session->id, 'weight_g' => 530]);
        $recorder = app(RecordShipmentWeightDeclaration::class);
        $shipment = ['shipmentId' => 123, 'trackingNumber' => 'TRACK-1', 'packageCount' => 1,
            'weight' => ['value' => 600, 'units' => 'grams']];
        $recorder->handle($store, '1001', '42', $shipment);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_labels'), 'can_write' => true]);
        Http::preventStrayRequests();
        $call = fn (array $input) => $this->withToken('ops_labels')->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'confirm-package-label-tool', 'arguments' => [
                'order_number' => '1001', 'shipment_id' => '123', ...$input,
            ]],
        ]);
        $preview = function (int $id) use ($call): string {
            $response = $call(['measurement_id' => $id, 'confirm' => false])->assertOk()->assertJsonPath('result.isError', false);

            return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR)['expected_revision'];
        };
        $revision = $preview($first->id);
        $this->assertDatabaseCount('package_label_links', 0);
        $call(['measurement_id' => $replacement->id, 'confirm' => true, 'expected_revision' => $revision])->assertJsonPath('result.isError', true);
        $call(['measurement_id' => $first->id, 'confirm' => true, 'expected_revision' => $revision])->assertJsonPath('result.isError', false);
        $call(['measurement_id' => $replacement->id, 'confirm' => true, 'expected_revision' => $preview($replacement->id)])->assertJsonPath('result.isError', false);
        $this->assertDatabaseCount('package_label_links', 2);
        $this->assertDatabaseHas('package_label_links', ['user_id' => $operator->id, 'measurement_id' => $replacement->id]);
        $weights = app(ReconcilePackageWeights::class);
        $row = $weights->handle($store, '1001', 1)['shipments'][0];
        $this->assertSame('package_linked', $row['link_status']);
        $this->assertSame(530, $row['measured']['weight_g']);
        $history = $weights->handle($store, '1001', 1, shipmentId: '123')['operator_link_history'];
        $this->assertSame([$replacement->id, $first->id], array_column($history, 'measurement_id'));

        $recorder->handle($store, '1001', '42', [...$shipment, 'shipmentId' => 124, 'trackingNumber' => 'TRACK-2']);
        $call(['shipment_id' => '124', 'measurement_id' => $replacement->id, 'confirm' => false])->assertJsonPath('result.isError', true);

        $recorder->handle($store, '1001', '42', [...$shipment, 'packageCount' => 2]);
        $call(['measurement_id' => $first->id, 'confirm' => false])->assertJsonPath('result.isError', true);
        $this->assertNull($weights->handle($store, '1001', 1, shipmentId: '123')['shipments'][0]['measured']);
        Http::assertNothingSent();
    }
}
