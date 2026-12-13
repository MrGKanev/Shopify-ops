<?php

namespace Tests\Feature;

use App\Application\Exports\CsvExporter;
use App\Application\Reports\ImportShippingBilling;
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
}
