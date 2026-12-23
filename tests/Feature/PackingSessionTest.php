<?php

namespace Tests\Feature;

use App\Integrations\Shopify\Contracts\ShopifyTransport;
use App\Models\McpAccessToken;
use App\Models\PackingSession;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PackingSessionTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_order_scanning_rejects_wrong_and_excess_items_and_requires_all_units(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $this->mock(ShopifyTransport::class)->shouldReceive('graphql')->times(3)->andReturn($this->order());
        $this->actingAs($operator)->post(route('packing.store'), ['order_number' => '#1001'])->assertRedirect();
        $session = $store->packingSessions()->firstOrFail();
        $this->get(route('packing.show', $session))->assertSeeText('000123');
        $this->post(route('packing.scan', $session), ['generation' => 1, 'code' => 'WRONG', 'token' => (string) Str::uuid()])->assertSessionHasErrors('code');
        $this->assertSame(0, $session->fresh()->lines[0]['scanned']);
        $token = (string) Str::uuid();
        $this->post(route('packing.scan', $session), ['generation' => 1, 'code' => '000123', 'token' => $token])->assertSessionHasNoErrors();
        $this->post(route('packing.scan', $session), ['generation' => 1, 'code' => '000123', 'token' => $token])->assertSessionHasNoErrors();
        $this->assertSame(1, $session->fresh()->lines[0]['scanned']);
        $this->post(route('packing.verify', $session), ['generation' => 1])->assertSessionHasErrors('packing');
        $this->post(route('packing.scan', $session), ['generation' => 1, 'code' => 'TEE', 'token' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->post(route('packing.scan', $session), ['generation' => 1, 'code' => 'TEE', 'token' => (string) Str::uuid()])->assertSessionHasErrors('code');
        $this->post(route('packing.verify', $session), ['generation' => 1])->assertSessionHasNoErrors();
        $this->assertSame('verified', $session->fresh()->status);
        $this->assertNotNull($session->fresh()->verified_at);
        $this->post(route('packing.scan', $session), ['generation' => 1, 'code' => 'TEE', 'token' => (string) Str::uuid()])->assertSessionHasErrors('code');
    }

    public function test_changed_order_cannot_be_verified_and_restart_clears_previous_scans(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $changed = $this->order();
        $changed['data']['orders']['nodes'][0]['updatedAt'] = '2026-10-28T13:00:00Z';
        $this->mock(ShopifyTransport::class)->shouldReceive('graphql')->times(3)->andReturn($this->order(), $changed, $changed);
        $this->actingAs($operator)->post(route('packing.store'), ['order_number' => '1001']);
        $session = $store->packingSessions()->firstOrFail();
        $this->post(route('packing.scan', $session), ['generation' => 1, 'code' => 'TEE', 'token' => (string) Str::uuid()]);
        $this->post(route('packing.verify', $session), ['generation' => 1])->assertSessionHasErrors('packing');
        $this->post(route('packing.store'), ['order_number' => '1001', 'restart' => 1])->assertSessionHasNoErrors();
        $this->assertSame(0, $session->fresh()->lines[0]['scanned']);
        $this->assertSame(1, $store->packingSessions()->count());
        $archived = Activity::query()->forSubject($session)->where('description', 'restart_packing_session')->sole();
        $this->assertSame(1, $archived->getProperty('generation'));
        $this->assertSame(1, $archived->getProperty('lines.0.scanned'));

    }

    public function test_ambiguous_barcodes_incomplete_sources_and_cancelled_orders_are_refused(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $ambiguous = $this->order();
        $line = $ambiguous['data']['orders']['nodes'][0]['lineItems']['nodes'][0];
        $line['variant']['id'] = 'gid://shopify/ProductVariant/2';
        $ambiguous['data']['orders']['nodes'][0]['lineItems']['nodes'][] = $line;
        $incomplete = $this->order();
        $incomplete['data']['orders']['nodes'][0]['lineItems']['pageInfo']['hasNextPage'] = true;
        $cancelled = $this->order();
        $cancelled['data']['orders']['nodes'][0]['cancelledAt'] = '2026-10-28T12:00:00Z';
        $this->mock(ShopifyTransport::class)->shouldReceive('graphql')->times(3)->andReturn($ambiguous, $incomplete, $cancelled);
        foreach (range(1, 3) as $attempt) {
            $this->actingAs($operator)->post(route('packing.store'), ['order_number' => '1001'])->assertSessionHasErrors('packing');
        }
        $this->assertSame(0, $store->packingSessions()->count());
    }

    public function test_packing_is_store_scoped_and_unavailable_to_viewers(): void
    {
        [$operator] = $this->userWithStore(true);
        $other = PackingSession::factory()->create();
        $this->actingAs($operator)->get(route('packing.show', $other))->assertNotFound();
        $this->post(route('packing.scan', $other), ['generation' => 1, 'code' => 'TEE', 'token' => (string) Str::uuid()])->assertNotFound();
        [$viewer] = $this->userWithStore();
        $this->actingAs($viewer)->get(route('packing.index'))->assertForbidden();
        $this->post(route('packing.store'), ['order_number' => '1001'])->assertForbidden();

        $this->assertSame(0, $other->fresh()->lines[0]['scanned'], 'A foreign session must not record the scan.');
        $this->assertSame(1, PackingSession::query()->count(), 'A viewer must not start a packing session.');
    }

    public function test_scans_and_verification_from_before_a_restart_cannot_affect_the_new_session(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $this->mock(ShopifyTransport::class)->shouldReceive('graphql')->times(2)->andReturn($this->order());
        $this->actingAs($operator)->post(route('packing.store'), ['order_number' => '1001']);
        $session = $store->packingSessions()->firstOrFail();
        $oldScan = ['code' => 'TEE', 'token' => (string) Str::uuid(), 'generation' => 1];
        $this->post(route('packing.scan', $session), $oldScan)->assertSessionHasNoErrors();
        $this->post(route('packing.store'), ['order_number' => '1001', 'restart' => 1])->assertSessionHasNoErrors();

        $this->post(route('packing.scan', $session), $oldScan)->assertSessionHasErrors('packing');
        $this->post(route('packing.verify', $session), ['generation' => 1])->assertSessionHasErrors('packing');

        $this->assertSame(0, $session->fresh()->lines[0]['scanned']);
        $this->assertNull($session->fresh()->verified_at);
        $this->post(route('packing.scan', $session), ['code' => 'TEE', 'token' => (string) Str::uuid(), 'generation' => 2])->assertSessionHasNoErrors();
        $this->assertSame(1, $session->fresh()->lines[0]['scanned']);
    }

    public function test_packaging_measurements_are_local_idempotent_and_preserved_across_generations(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $this->mock(ShopifyTransport::class)->shouldReceive('graphql')->times(2)->andReturn($this->order());
        $this->actingAs($operator)->post(route('packing.store'), ['order_number' => '1001'])->assertRedirect();
        $session = $store->packingSessions()->sole();
        $input = ['generation' => 1, 'submission_id' => (string) Str::uuid(), 'package_number' => 1,
            'weight_g' => 600, 'length_mm' => 150, 'width_mm' => 100, 'height_mm' => 80];
        $this->post(route('packing.measure', $session), $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('packing.measure', $session), $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('packing.measure', $session), [...$input, 'weight_g' => 601])->assertSessionHasErrors('weight_g');
        $this->assertSame(600, $session->measurements()->sole()->weight_g);
        $this->get(route('packing.show', $session))->assertOk()->assertSeeText('Measured packages')->assertSeeText('600');

        $this->post(route('packing.store'), ['order_number' => '1001', 'restart' => 1])->assertSessionHasNoErrors();
        $this->post(route('packing.measure', $session), $input)->assertSessionHasErrors('packing');
        $this->post(route('packing.measure', $session), [...$input, 'generation' => 2, 'submission_id' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame([1, 2], $session->measurements()->orderBy('id')->pluck('generation')->all());
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_measure')]);
        $this->withToken('ops_measure')->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'order-operations-tool', 'arguments' => ['order_number' => '1001']],
        ])->assertOk()->assertJsonPath('result.isError', false)->assertSee('package_measurements')->assertSee('weight_g')->assertDontSee($input['submission_id']);

        $this->post(route('packing.measure', PackingSession::factory()->create()), $input)->assertNotFound();
    }

    #[TestWith(['generation', 0, 'The generation field must be at least 1.'])]
    #[TestWith(['generation', 1.5, 'The generation field must be an integer.'])]
    #[TestWith(['submission_id', 'invalid', 'The submission id field must be a valid UUID.'])]
    #[TestWith(['package_number', 101, 'The package number field must not be greater than 100.'])]
    #[TestWith(['package_number', 0, 'The package number field must be at least 1.'])]
    #[TestWith(['package_number', 1.5, 'The package number field must be an integer.'])]
    #[TestWith(['weight_g', 1.5, 'The weight g field must be an integer.'])]
    #[TestWith(['weight_g', 0, 'The weight g field must be at least 1.'])]
    #[TestWith(['weight_g', 1000001, 'The weight g field must not be greater than 1000000.'])]
    #[TestWith(['length_mm', 0, 'The length mm field must be at least 1.'])]
    #[TestWith(['length_mm', 10001, 'The length mm field must not be greater than 10000.'])]
    #[TestWith(['length_mm', 1.5, 'The length mm field must be an integer.'])]
    #[TestWith(['width_mm', 0, 'The width mm field must be at least 1.'])]
    #[TestWith(['width_mm', 10001, 'The width mm field must not be greater than 10000.'])]
    #[TestWith(['width_mm', 1.5, 'The width mm field must be an integer.'])]
    #[TestWith(['height_mm', null, 'The height mm field is required.'])]
    #[TestWith(['height_mm', 0, 'The height mm field must be at least 1.'])]
    #[TestWith(['height_mm', 10001, 'The height mm field must not be greater than 10000.'])]
    #[TestWith(['height_mm', 1.5, 'The height mm field must be an integer.'])]
    #[TestWith(['package_tracking', ['tracking'], 'The package tracking field must be a string.'])]
    #[TestWith(['package_type', ['box'], 'The package type field must be a string.'])]
    public function test_invalid_measurements_are_rejected_without_recording_a_package(string $field, mixed $value, string $message): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $session = PackingSession::factory()->for($store)->create(['created_by' => $operator->id]);
        $input = ['generation' => 1, 'submission_id' => (string) Str::uuid(), 'package_number' => 1,
            'weight_g' => 600, 'length_mm' => 150, 'width_mm' => 100, 'height_mm' => 80];

        $this->actingAs($operator)->post(route('packing.measure', $session), [...$input, $field => $value])
            ->assertSessionHasErrors([$field => $message]);

        $this->assertSame(0, $session->measurements()->count());
    }

    public function test_measurements_require_all_mandatory_fields(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $session = PackingSession::factory()->for($store)->create(['created_by' => $operator->id]);

        $this->actingAs($operator)->post(route('packing.measure', $session), [])->assertSessionHasErrors([
            'generation' => 'The generation field is required.',
            'submission_id' => 'The submission id field is required.',
            'package_number' => 'The package number field is required.',
            'weight_g' => 'The weight g field is required.',
            'length_mm' => 'The length mm field is required.',
            'width_mm' => 'The width mm field is required.',
            'height_mm' => 'The height mm field is required.',
        ]);

        $this->assertSame(0, $session->measurements()->count());
    }

    #[DataProvider('oversizedMeasurementText')]
    public function test_measurement_rejects_oversized_optional_text(string $field, string $value, string $message): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $session = PackingSession::factory()->for($store)->create(['created_by' => $operator->id]);
        $input = ['generation' => 1, 'submission_id' => (string) Str::uuid(), 'package_number' => 1,
            'weight_g' => 600, 'length_mm' => 150, 'width_mm' => 100, 'height_mm' => 80];

        $this->actingAs($operator)->post(route('packing.measure', $session), [...$input, $field => $value])
            ->assertSessionHasErrors([$field => $message]);

        $this->assertSame(0, $session->measurements()->count());
    }

    /** @return array<string, array{string, string, string}> */
    public static function oversizedMeasurementText(): array
    {
        return [
            'tracking' => ['package_tracking', str_repeat('T', 101), 'The package tracking field must not be greater than 100 characters.'],
            'package type' => ['package_type', str_repeat('B', 81), 'The package type field must not be greater than 80 characters.'],
        ];
    }

    public function test_measurement_accepts_maximum_dimensions_and_optional_text_lengths(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $session = PackingSession::factory()->for($store)->create(['created_by' => $operator->id]);
        $input = [
            'generation' => 1, 'submission_id' => (string) Str::uuid(), 'package_number' => 100,
            'weight_g' => 1000000, 'length_mm' => 10000, 'width_mm' => 10000, 'height_mm' => 10000,
            'package_tracking' => str_repeat('T', 100), 'package_type' => str_repeat('B', 80),
        ];

        $this->actingAs($operator)->post(route('packing.measure', $session), $input)->assertSessionHasNoErrors();

        unset($input['package_tracking']);
        $this->assertDatabaseHas('package_measurements', ['packing_session_id' => $session->id, ...$input]);
    }

    /** @return array<string, mixed> */
    private function order(): array
    {
        return ['data' => ['orders' => ['pageInfo' => ['hasNextPage' => false], 'nodes' => [[
            'id' => 'gid://shopify/Order/1001', 'name' => '#1001', 'updatedAt' => '2026-10-28T12:00:00Z', 'cancelledAt' => null, 'test' => false,
            'lineItems' => ['pageInfo' => ['hasNextPage' => false], 'nodes' => [
                ['id' => 'gid://shopify/LineItem/1', 'name' => 'Tee', 'sku' => 'TEE', 'requiresShipping' => true, 'unfulfilledQuantity' => 2, 'variant' => ['id' => 'gid://shopify/ProductVariant/1', 'barcode' => '000123']],
                ['id' => 'gid://shopify/LineItem/2', 'name' => 'Digital', 'sku' => '', 'requiresShipping' => false, 'unfulfilledQuantity' => 1],
            ]],
        ]]]]];
    }
}
