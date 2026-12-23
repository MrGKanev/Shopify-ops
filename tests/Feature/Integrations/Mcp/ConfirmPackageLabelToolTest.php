<?php

namespace Tests\Feature\Integrations\Mcp;

use App\Application\Reports\RecordShipmentWeightDeclaration;
use App\Models\McpAccessToken;
use App\Models\PackageMeasurement;
use App\Models\PackingSession;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ConfirmPackageLabelToolTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const array SHIPMENT = ['shipmentId' => 123, 'trackingNumber' => 'TRACK-1', 'packageCount' => 1, 'weight' => ['value' => 600, 'units' => 'grams']];

    /** @return array{0: User, 1: Store, 2: PackageMeasurement} */
    private function shipmentWithMeasurement(bool $canWrite = true, string $token = 'ops_label_write'): array
    {
        [$operator, $store] = $this->userWithStore(true);
        $session = PackingSession::factory()->for($store)->create(['order_number' => '#1001']);
        $measurement = PackageMeasurement::factory()->create(['packing_session_id' => $session->id]);
        app(RecordShipmentWeightDeclaration::class)->handle($store, '1001', '42', self::SHIPMENT);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', $token), 'can_write' => $canWrite]);

        return [$operator, $store, $measurement];
    }

    /** @param array<string, mixed> $arguments */
    private function callTool(array $arguments, string $token = 'ops_label_write'): TestResponse
    {
        return $this->withToken($token)->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'confirm-package-label-tool', 'arguments' => ['order_number' => '1001', 'shipment_id' => '123', ...$arguments]],
        ])->assertOk();
    }

    /** @return array<string, mixed> */
    private function toolOutput(TestResponse $response): array
    {
        $response->assertJsonPath('result.isError', false);

        return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function preview(int $measurementId, string $token = 'ops_label_write'): string
    {
        return $this->toolOutput($this->callTool(['measurement_id' => $measurementId, 'confirm' => false], $token))['expected_revision'];
    }

    public function test_read_only_tokens_neither_list_nor_run_the_tool(): void
    {
        [, , $measurement] = $this->shipmentWithMeasurement(false, 'ops_label_read');

        $this->withToken('ops_label_read')->postJson('/mcp/ops', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertOk()->assertDontSee('confirm-package-label-tool');
        $this->withToken('ops_label_read')->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params' => ['name' => 'confirm-package-label-tool', 'arguments' => ['order_number' => '1001', 'shipment_id' => '123', 'measurement_id' => $measurement->id, 'confirm' => false]],
        ])->assertStatus(400)->assertJsonPath('error.message', 'Tool [confirm-package-label-tool] not found.');

        $this->assertDatabaseCount('package_label_links', 0);
    }

    public function test_preview_writes_nothing_and_a_revision_confirms_exactly_one_link(): void
    {
        [$operator, , $measurement] = $this->shipmentWithMeasurement();

        $preview = $this->toolOutput($this->callTool(['measurement_id' => $measurement->id, 'confirm' => false]));
        $this->assertDatabaseCount('package_label_links', 0);
        $this->assertTrue($preview['confirmation_required']);
        $this->assertSame($measurement->id, $preview['measurement']['id']);
        $this->assertNull($preview['previous_measurement_id']);

        $confirmed = $this->toolOutput($this->callTool(['measurement_id' => $measurement->id, 'confirm' => true, 'expected_revision' => $preview['expected_revision']]));
        $this->callTool(['measurement_id' => $measurement->id, 'confirm' => true, 'expected_revision' => $preview['expected_revision']])
            ->assertJsonPath('result.isError', true);
        $repeated = $this->toolOutput($this->callTool(['measurement_id' => $measurement->id, 'confirm' => true, 'expected_revision' => $this->preview($measurement->id)]));

        $this->assertSame('confirmed', $confirmed['status']);
        $this->assertSame(['link_id' => $confirmed['link_id'], 'status' => 'already_confirmed'], $repeated);
        $this->assertDatabaseCount('package_label_links', 1);
        $this->assertDatabaseHas('package_label_links', ['id' => $confirmed['link_id'], 'measurement_id' => $measurement->id, 'user_id' => $operator->id]);
    }

    public function test_confirmation_without_or_with_a_forged_revision_is_refused(): void
    {
        [, , $measurement] = $this->shipmentWithMeasurement();

        $this->callTool(['measurement_id' => $measurement->id, 'confirm' => true])->assertJsonPath('result.isError', true);
        $this->callTool(['measurement_id' => $measurement->id, 'confirm' => true, 'expected_revision' => str_repeat('a', 64)])
            ->assertJsonPath('result.isError', true)->assertSee('Request a new preview.');

        $this->assertDatabaseCount('package_label_links', 0);
    }

    public function test_a_preview_revision_cannot_be_confirmed_by_another_operator(): void
    {
        [, $store, $measurement] = $this->shipmentWithMeasurement();
        $colleague = User::factory()->operator()->create();
        $colleague->stores()->attach($store);
        McpAccessToken::factory()->for($store)->for($colleague)->create(['token_hash' => hash('sha256', 'ops_colleague'), 'can_write' => true]);
        $revision = $this->preview($measurement->id);

        $this->callTool(['measurement_id' => $measurement->id, 'confirm' => true, 'expected_revision' => $revision], 'ops_colleague')
            ->assertJsonPath('result.isError', true);

        $this->assertDatabaseCount('package_label_links', 0);
    }

    public function test_a_measurement_from_another_store_with_the_same_order_number_is_refused(): void
    {
        $this->shipmentWithMeasurement();
        $otherSession = PackingSession::factory()->for(Store::factory())->create(['order_number' => '#1001']);
        $foreign = PackageMeasurement::factory()->create(['packing_session_id' => $otherSession->id]);

        $this->callTool(['measurement_id' => $foreign->id, 'confirm' => false])
            ->assertJsonPath('result.isError', true)->assertSee('same unambiguous order');

        $this->assertDatabaseCount('package_label_links', 0);
    }

    public function test_a_measurement_already_confirmed_for_another_shipment_is_refused(): void
    {
        [, $store, $measurement] = $this->shipmentWithMeasurement();
        $this->toolOutput($this->callTool(['measurement_id' => $measurement->id, 'confirm' => true, 'expected_revision' => $this->preview($measurement->id)]));
        app(RecordShipmentWeightDeclaration::class)->handle($store, '1001', '42', [...self::SHIPMENT, 'shipmentId' => 124, 'trackingNumber' => 'TRACK-2']);

        $this->callTool(['shipment_id' => '124', 'measurement_id' => $measurement->id, 'confirm' => false])->assertJsonPath('result.isError', true);

        $this->assertDatabaseCount('package_label_links', 1);
    }
}
