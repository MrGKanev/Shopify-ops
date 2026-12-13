<?php

namespace Tests\Feature;

use App\Application\Reports\CompareReturnReceipts;
use App\Models\WarehouseReceipt;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WarehouseReceiptTest extends TestCase
{
    use LazilyRefreshDatabase;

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
        $disposition = ['id' => 'restock-1', 'type' => 'RESTOCKED', 'location' => ['id' => $receipt['location_gid']], 'quantity' => 2, 'createdAt' => now()->toIso8601String()];
        $line = ['fulfillmentLineItem' => ['id' => $receipt['fulfillment_line_gid']]];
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

        $this->post(route('warehouse-receipts.reverse', $stored))->assertRedirect();
        $this->post(route('warehouse-receipts.reverse', $stored))->assertRedirect();
        $this->assertDatabaseCount('warehouse_receipts', 3);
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
