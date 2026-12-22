<?php

namespace Tests\Feature;

use App\Application\Reports\CompareReturnReceipts;
use App\Models\WarehouseReceipt;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WarehouseReceiptTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @param array<string, mixed> $overrides */
    #[DataProvider('invalidReceiptInputs')]
    public function test_invalid_receipt_input_is_rejected_without_recording_evidence(array $overrides, string $field, string $message): void
    {
        [$operator] = $this->userWithStore(true);
        $receipt = [
            'reference' => 'warehouse-101',
            'return_gid' => 'gid://shopify/Return/100',
            'fulfillment_line_gid' => 'gid://shopify/FulfillmentLineItem/200',
            'location_gid' => 'gid://shopify/Location/300',
            'quantity' => 1,
        ];

        $this->actingAs($operator)->post(route('warehouse-receipts.store'), [...$receipt, ...$overrides])
            ->assertSessionHasErrors([$field => $message]);

        $this->assertDatabaseCount('warehouse_receipts', 0);
    }

    /** @return array<string, array{array<string, mixed>, string, string}> */
    public static function invalidReceiptInputs(): array
    {
        return [
            'reference characters' => [['reference' => 'warehouse 101'], 'reference', 'The reference field format is invalid.'],
            'reference length' => [['reference' => str_repeat('a', 91)], 'reference', 'The reference field must not be greater than 90 characters.'],
            'return resource type' => [['return_gid' => 'gid://shopify/Order/100'], 'return_gid', 'The return gid field format is invalid.'],
            'return id length' => [['return_gid' => 'gid://shopify/Return/'.str_repeat('1', 33)], 'return_gid', 'The return gid field format is invalid.'],
            'fulfillment resource type' => [['fulfillment_line_gid' => 'gid://shopify/LineItem/200'], 'fulfillment_line_gid', 'The fulfillment line gid field format is invalid.'],
            'location resource type' => [['location_gid' => 'gid://shopify/Order/300'], 'location_gid', 'The location gid field format is invalid.'],
            'quantity zero' => [['quantity' => 0], 'quantity', 'The quantity field must be at least 1.'],
            'quantity above maximum' => [['quantity' => 10001], 'quantity', 'The quantity field must not be greater than 10000.'],
            'fractional quantity' => [['quantity' => 1.5], 'quantity', 'The quantity field must be an integer.'],
        ];
    }

    public function test_receipt_requires_all_evidence_fields(): void
    {
        [$operator] = $this->userWithStore(true);

        $this->actingAs($operator)->post(route('warehouse-receipts.store'), [])->assertSessionHasErrors([
            'reference' => 'The reference field is required.',
            'return_gid' => 'The return gid field is required.',
            'fulfillment_line_gid' => 'The fulfillment line gid field is required.',
            'location_gid' => 'The location gid field is required.',
            'quantity' => 'The quantity field is required.',
        ]);

        $this->assertDatabaseCount('warehouse_receipts', 0);
    }

    public function test_local_receipts_are_idempotent_reversible_and_compared_with_independent_shopify_evidence(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        Http::preventStrayRequests();
        $receipt = [
            'reference' => 'warehouse-101', 'return_gid' => 'gid://shopify/Return/100',
            'fulfillment_line_gid' => 'gid://shopify/FulfillmentLineItem/200',
            'location_gid' => 'gid://shopify/Location/300', 'quantity' => 1,
        ];
        $this->actingAs($operator)->get(route('warehouse-receipts.index'))->assertOk()->assertSeeText('Record warehouse receipt');
        $this->post(route('warehouse-receipts.store'), $receipt)->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('warehouse-receipts.store'), $receipt)->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('warehouse-receipts.store'), [...$receipt, 'quantity' => 3])->assertSessionHasErrors('reference');
        $this->assertDatabaseCount('warehouse_receipts', 1);
        $stored = WarehouseReceipt::query()->sole();
        WarehouseReceipt::factory()->create(['quantity' => 50]);
        $disposition = ['id' => 'restock-1', 'type' => 'RESTOCKED', 'location' => ['id' => $receipt['location_gid'], 'name' => 'Main warehouse'], 'quantity' => 2, 'createdAt' => now()->toIso8601String()];
        $line = ['fulfillmentLineItem' => ['id' => $receipt['fulfillment_line_gid'], 'lineItem' => ['sku' => 'PACK-100']]];
        $returns = [[
            'id' => $receipt['return_gid'], 'name' => 'RMA-1', 'order' => ['name' => '#1001'],
            'return_lines' => [$line], 'reverse_lines' => [[...$line, 'dispositions' => [$disposition, $disposition]]],
        ]];
        $compare = app(CompareReturnReceipts::class);
        $result = $compare->handle($store, $returns, CarbonImmutable::now())[0];
        $this->assertSame([$stored->id], $result['receipt_ids']);
        $this->assertSame(['restock-1'], $result['disposition_ids']);
        $this->assertSame('restocked_above_receipts', $result['status']);
        $this->assertSame(2, $result['restocked_quantity']);
        $case = $store->operationalIssues()->sole();
        $this->assertSame($case->id, $result['case_id']);
        $this->get(route('operational-issues.show', $case))->assertOk()->assertSeeText('Warehouse receipt evidence')->assertSeeText('restock-1');
        $this->assertSame($case->id, $compare->handle($store, $returns, CarbonImmutable::now())[0]['case_id']);

        $prefill = URL::temporarySignedRoute('warehouse-receipts.index', now()->addHour(), [
            'context_store' => $store->id,
            ...array_intersect_key($result, array_flip(['return_gid', 'fulfillment_line_gid', 'location_gid', 'order_number', 'sku', 'location_name'])),
        ]);
        $this->get($prefill)->assertOk()->assertSeeText('PACK-100')->assertSeeText('Main warehouse')->assertSeeText('#1001');
        $this->get(str_replace('PACK-100', 'INJECTED-SKU', $prefill))->assertOk()->assertDontSee('INJECTED-SKU');

        $this->post(route('warehouse-receipts.store'), [...$receipt, 'reference' => 'warehouse-102'])->assertRedirect();
        $secondReceipt = WarehouseReceipt::query()->where('reference', 'warehouse-102')->sole();
        $this->get(route('operational-issues.show', $case))->assertOk()->assertSeeText('Quantities match');
        $this->assertSame(1, $case->fresh()->payload['warehouse_quantity']);
        $this->assertTrue($case->fresh()->status->isActive());

        $this->travel(1)->minute();
        $newDisposition = [...$disposition, 'id' => 'restock-2', 'quantity' => 3];
        $returns[0]['reverse_lines'][0]['dispositions'] = [$newDisposition];
        $this->assertSame($case->id, $compare->handle($store, $returns, CarbonImmutable::now())[0]['case_id']);
        $this->get(route('operational-issues.show', $case))->assertOk()->assertSeeText('restock-1')->assertSeeText('restock-2')->assertSeeText('Restock exceeds recorded receipts');
        $this->post(route('warehouse-receipts.reverse', $secondReceipt))->assertRedirect();

        $this->post(route('warehouse-receipts.reverse', $stored))->assertRedirect();
        $this->post(route('warehouse-receipts.reverse', $stored))->assertRedirect();
        $this->assertDatabaseCount('warehouse_receipts', 5);
        $this->get(route('operational-issues.show', $case))->assertOk()->assertSeeText('Physical receipt unverified');
        $this->assertSame('unverified', $compare->handle($store, $returns, CarbonImmutable::now())[0]['status']);
        Http::assertNothingSent();
    }

    public function test_receipt_register_restricts_viewers_and_foreign_receipts(): void
    {
        [$operator] = $this->userWithStore(true);
        [$viewer] = $this->userWithStore();
        $foreign = WarehouseReceipt::factory()->create(['reference' => 'hidden-reference']);

        $this->actingAs($operator)->get(route('warehouse-receipts.index'))->assertOk()->assertDontSee('hidden-reference');
        $this->post(route('warehouse-receipts.reverse', $foreign))->assertNotFound();
        $this->actingAs($viewer)->post(route('warehouse-receipts.store'))->assertForbidden();
    }
}
