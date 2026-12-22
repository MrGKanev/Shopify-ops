<?php

namespace Tests\Feature;

use App\Application\Reports\RunInventoryForecastReport;
use App\Domain\Reports\ReplenishmentCalculator;
use App\Integrations\Shopify\Contracts\ShopifyCatalog;
use App\Models\InboundStock;
use App\Models\ReplenishmentItem;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReplenishmentTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_replenishment_item_and_import_reject_invalid_data(): void
    {
        [$admin, $store] = $this->admin();
        $supplier = Supplier::factory()->for($store)->create();

        $this->actingAs($admin)->post(route('admin.replenishment.items.store'), [
            'sku' => "SKU\nINJECTED",
            'supplier_id' => $supplier->id,
            'minimum_quantity' => 0,
            'case_pack' => 1000001,
            'lead_time_days' => 731,
        ])->assertSessionHasErrors(['sku', 'minimum_quantity', 'case_pack', 'lead_time_days']);
        $this->post(route('admin.replenishment.items.import'), [
            'file' => UploadedFile::fake()->create('items.pdf', 1, 'application/pdf'),
        ])->assertSessionHasErrors('file');

        $this->assertSame(0, $store->replenishmentItems()->count());
    }

    public function test_invalid_inbound_stock_cannot_change_replenishment_inputs(): void
    {
        [$admin, $store] = $this->admin();
        $url = route('admin.replenishment.inbound.store');
        $valid = ['sku' => 'A', 'quantity' => 5, 'expected_on' => '2026-12-20'];

        $this->actingAs($admin)->post($url, [...$valid, 'quantity' => 1.5])
            ->assertSessionHasErrors(['quantity' => 'The quantity field must be an integer.']);
        $this->post($url, [...$valid, 'quantity' => 1000001, 'expected_on' => '2026-02-30'])
            ->assertSessionHasErrors([
                'quantity' => 'The quantity field must not be greater than 1000000.',
                'expected_on' => 'The expected on field must match the format Y-m-d.',
            ]);

        $this->assertSame(0, $store->inboundStocks()->count());
    }

    public function test_import_rejects_missing_unsupported_and_oversized_files_without_changing_items(): void
    {
        [$admin, $store] = $this->admin();
        $supplier = Supplier::factory()->for($store)->create();
        $item = ReplenishmentItem::factory()->for($store)->for($supplier)->create(['sku' => 'EXISTING', 'case_pack' => 3]);

        $this->actingAs($admin)->post(route('admin.replenishment.items.import'), [])
            ->assertSessionHasErrors(['file' => 'The file field is required.']);
        $this->post(route('admin.replenishment.items.import'), ['file' => UploadedFile::fake()->create('items.pdf', 1, 'application/pdf')])
            ->assertSessionHasErrors(['file' => 'The file field must have one of the following extensions: csv, txt.']);
        $this->post(route('admin.replenishment.items.import'), ['file' => UploadedFile::fake()->create('items.csv', 513, 'text/csv')])
            ->assertSessionHasErrors(['file' => 'The file field must not be greater than 512 kilobytes.']);

        $this->assertSame(1, $store->replenishmentItems()->count());
        $this->assertSame(3, $item->fresh()->case_pack);
    }

    #[DataProvider('invalidSupplierFields')]
    public function test_invalid_supplier_fields_do_not_create_a_supplier(string $field, mixed $value, string $message): void
    {
        [$admin, $store] = $this->admin();
        $input = ['name' => 'Acme', 'lead_time_days' => 7, 'safety_days' => 5, 'cover_days' => 30];

        $this->actingAs($admin)->post(route('admin.replenishment.suppliers.store'), [...$input, $field => $value])
            ->assertSessionHasErrors([$field => $message]);

        $this->assertSame(0, $store->suppliers()->count());
    }

    /** @return array<string, array{string, mixed, string}> */
    public static function invalidSupplierFields(): array
    {
        return [
            'name control character' => ['name', "Acme\nInc", 'The name field format is invalid.'],
            'name too long' => ['name', str_repeat('a', 101), 'The name field must not be greater than 100 characters.'],
            'name type' => ['name', ['Acme'], 'The name field must be a string.'],
            'lead negative' => ['lead_time_days', -1, 'The lead time days field must be at least 0.'],
            'lead maximum' => ['lead_time_days', 731, 'The lead time days field must not be greater than 730.'],
            'lead fractional' => ['lead_time_days', 1.5, 'The lead time days field must be an integer.'],
            'safety negative' => ['safety_days', -1, 'The safety days field must be at least 0.'],
            'safety maximum' => ['safety_days', 731, 'The safety days field must not be greater than 730.'],
            'safety fractional' => ['safety_days', 1.5, 'The safety days field must be an integer.'],
            'cover negative' => ['cover_days', -1, 'The cover days field must be at least 0.'],
            'cover maximum' => ['cover_days', 731, 'The cover days field must not be greater than 730.'],
            'cover fractional' => ['cover_days', 1.5, 'The cover days field must be an integer.'],
        ];
    }

    public function test_supplier_requires_all_settings(): void
    {
        [$admin, $store] = $this->admin();

        $this->actingAs($admin)->post(route('admin.replenishment.suppliers.store'), [])->assertSessionHasErrors([
            'name' => 'The name field is required.',
            'lead_time_days' => 'The lead time days field is required.',
            'safety_days' => 'The safety days field is required.',
            'cover_days' => 'The cover days field is required.',
        ]);

        $this->assertSame(0, $store->suppliers()->count());
    }

    public function test_supplier_accepts_boundary_settings(): void
    {
        [$admin, $store] = $this->admin();
        $input = ['name' => str_repeat('a', 100), 'lead_time_days' => 0, 'safety_days' => 730, 'cover_days' => 730];

        $this->actingAs($admin)->post(route('admin.replenishment.suppliers.store'), $input)->assertSessionHasNoErrors();

        $this->assertDatabaseHas('suppliers', ['store_id' => $store->id, ...$input]);
    }

    #[DataProvider('invalidItemFields')]
    public function test_invalid_item_settings_do_not_create_a_replenishment_item(string $field, mixed $value, string $message): void
    {
        [$admin, $store] = $this->admin();
        $supplier = Supplier::factory()->for($store)->create();
        $input = ['sku' => 'SKU-1', 'supplier_id' => $supplier->id];

        $this->actingAs($admin)->post(route('admin.replenishment.items.store'), [...$input, $field => $value])
            ->assertSessionHasErrors([$field => $message]);

        $this->assertSame(0, $store->replenishmentItems()->count());
    }

    /** @return array<string, array{string, mixed, string}> */
    public static function invalidItemFields(): array
    {
        return [
            'sku length' => ['sku', str_repeat('a', 256), 'The sku field must not be greater than 255 characters.'],
            'supplier type' => ['supplier_id', 'abc', 'The supplier id field must be an integer.'],
            'minimum zero' => ['minimum_quantity', 0, 'The minimum quantity field must be at least 1.'],
            'minimum maximum' => ['minimum_quantity', 1000001, 'The minimum quantity field must not be greater than 1000000.'],
            'minimum fractional' => ['minimum_quantity', 1.5, 'The minimum quantity field must be an integer.'],
            'case zero' => ['case_pack', 0, 'The case pack field must be at least 1.'],
            'case maximum' => ['case_pack', 1000001, 'The case pack field must not be greater than 1000000.'],
            'case fractional' => ['case_pack', 1.5, 'The case pack field must be an integer.'],
            'lead negative' => ['lead_time_days', -1, 'The lead time days field must be at least 0.'],
            'safety maximum' => ['safety_days', 731, 'The safety days field must not be greater than 730.'],
            'cover maximum' => ['cover_days', 731, 'The cover days field must not be greater than 730.'],
        ];
    }

    #[DataProvider('invalidInboundFields')]
    public function test_invalid_inbound_fields_do_not_record_stock(string $field, mixed $value, string $message): void
    {
        [$admin, $store] = $this->admin();
        $input = ['sku' => 'SKU-1', 'quantity' => 5, 'expected_on' => '2026-12-20'];

        $this->actingAs($admin)->post(route('admin.replenishment.inbound.store'), [...$input, $field => $value])
            ->assertSessionHasErrors([$field => $message]);

        $this->assertSame(0, $store->inboundStocks()->count());
    }

    /** @return array<string, array{string, mixed, string}> */
    public static function invalidInboundFields(): array
    {
        return [
            'sku control character' => ['sku', "SKU\n1", 'The sku field format is invalid.'],
            'sku length' => ['sku', str_repeat('a', 256), 'The sku field must not be greater than 255 characters.'],
            'sku type' => ['sku', ['SKU'], 'The sku field must be a string.'],
            'quantity zero' => ['quantity', 0, 'The quantity field must be at least 1.'],
            'date format' => ['expected_on', '20/12/2026', 'The expected on field must match the format Y-m-d.'],
        ];
    }

    /** Sold 60 in 30 days over 10+5+30 days needs 90; inbound counts when due within 15 days. */
    #[DataProvider('calculations')]
    public function test_the_quantity_follows_demand_stock_inbound_minimum_and_case_size(int $stock, ?int $minimum, ?int $pack, array $inbound, int $expected): void
    {
        $settings = ['lead_time_days' => 10, 'safety_days' => 5, 'cover_days' => 30, 'minimum_quantity' => $minimum, 'case_pack' => $pack];

        $this->assertSame($expected, (new ReplenishmentCalculator)->calculate(60, $stock, $settings, $inbound, '2026-12-01')['quantity']);
    }

    public static function calculations(): array
    {
        return [
            'shortfall' => [20, null, null, [], 70],
            'enough stock ignores minimum' => [90, 100, 12, [], 0],
            'minimum' => [80, 25, null, [], 25],
            'whole cases after minimum' => [80, 25, 12, [], 36],
            'inbound due on the last counted day' => [20, null, null, [['quantity' => 50, 'expected_on' => '2026-12-16']], 20],
            'later and overdue inbound ignored' => [20, null, null, [['quantity' => 50, 'expected_on' => '2026-12-17'], ['quantity' => 50, 'expected_on' => '2026-11-30']], 70],
            'oversold stock adds to the order' => [-5, null, null, [], 95],
        ];
    }

    public function test_forecast_rows_carry_the_inputs_used_and_only_this_stores_settings(): void
    {
        $store = Store::factory()->create();
        $supplier = Supplier::factory()->for($store)->create();
        ReplenishmentItem::factory()->for($store)->for($supplier)->create(['sku' => 'A', 'cover_days' => 15]);
        InboundStock::factory()->for($store)->create(['sku' => 'A', 'quantity' => 4]);
        InboundStock::factory()->for($store)->create(['sku' => 'A', 'quantity' => 100, 'received_at' => now()]);
        ReplenishmentItem::factory()->create(['sku' => 'B']);
        $this->catalog(['A', 'B', 'a']);

        $rows = collect(app(RunInventoryForecastReport::class)->handle($store, '2026-11-01', '2026-12-01')->rows)->keyBy('sku');

        $this->assertSame(26, $rows['A']['reorder_quantity']);
        $this->assertSame(4, $rows['A']['reorder_inbound']);
        $this->assertSame(15, $rows['A']['reorder_cover_days']);
        $this->assertSame(10, $rows['A']['reorder_lead_time_days']);
        $this->assertSame(['not_configured', null], [$rows['B']['reorder_status'], $rows['B']['reorder_quantity']]);
        $this->assertSame('not_configured', $rows['a']['reorder_status']);
    }

    #[DataProvider('unreliableInputs')]
    public function test_no_quantity_is_shown_for_unreliable_inputs(array $skus, bool $truncated, string $status): void
    {
        $store = Store::factory()->create();
        ReplenishmentItem::factory()->for($store)->create(['sku' => 'A']);
        $this->catalog($skus, $truncated);

        $row = app(RunInventoryForecastReport::class)->handle($store, '2026-11-01', '2026-12-01')->rows[0];

        $this->assertSame([$status, null], [$row['reorder_status'], $row['reorder_quantity']]);
    }

    public static function unreliableInputs(): array
    {
        return ['shared SKU' => [['A', 'A'], false, 'duplicate_sku'], 'truncated sales' => [['A'], true, 'incomplete_sales']];
    }

    public function test_the_report_screen_shows_the_suggestion(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        ReplenishmentItem::factory()->for($store)->create(['sku' => 'A']);
        $this->catalog(['A']);

        $this->actingAs($operator)->post(route('reports.inventory-forecast.store'))->assertOk()->assertSeeText('Suggested order')->assertSeeText('needed 45 for 10+5+30 days, inbound 0');
    }

    public function test_an_administrator_manages_suppliers_skus_and_inbound_stock(): void
    {
        [$admin, $store] = $this->admin();
        $this->actingAs($admin);
        $supplier = ['name' => 'Acme', 'lead_time_days' => 7, 'safety_days' => 0, 'cover_days' => 30];
        $this->post(route('admin.replenishment.suppliers.store'), $supplier)->assertSessionHasNoErrors();
        $this->post(route('admin.replenishment.suppliers.store'), ['name' => ' acme ', 'lead_time_days' => 9] + $supplier)->assertSessionHasNoErrors();
        $saved = $store->suppliers()->sole();
        $this->assertSame(9, $saved->lead_time_days);

        $this->post(route('admin.replenishment.items.store'), ['sku' => 'A', 'supplier_id' => $saved->id, 'case_pack' => 6])->assertSessionHasNoErrors();
        $this->delete(route('admin.replenishment.suppliers.destroy', $saved->id))->assertSessionHasErrors('supplier');
        $this->post(route('admin.replenishment.inbound.store'), ['sku' => 'A', 'quantity' => 5, 'expected_on' => '2026-12-20'])->assertSessionHasNoErrors();
        $delivery = $store->inboundStocks()->sole();
        $this->get(route('admin.replenishment.index'))->assertOk()->assertSeeText('acme')->assertSeeText('2026-12-20');
        $this->post(route('admin.replenishment.inbound.receive', $delivery->id))->assertSessionHasNoErrors();
        $this->assertNotNull($delivery->refresh()->received_at);
        $this->delete(route('admin.replenishment.items.destroy', $store->replenishmentItems()->sole()->id));
        $this->delete(route('admin.replenishment.suppliers.destroy', $saved->id))->assertSessionHasNoErrors();
        $this->assertSame(0, $store->suppliers()->count());
    }

    public function test_other_stores_records_are_out_of_reach_and_operators_are_refused(): void
    {
        [$admin, $store] = $this->admin();
        $item = ReplenishmentItem::factory()->create();
        $delivery = InboundStock::factory()->create();
        $this->actingAs($admin);

        $this->post(route('admin.replenishment.items.store'), ['sku' => 'A', 'supplier_id' => $item->supplier_id])->assertNotFound();
        $this->delete(route('admin.replenishment.items.destroy', $item->id))->assertNotFound();
        $this->delete(route('admin.replenishment.suppliers.destroy', $item->supplier_id))->assertNotFound();
        $this->post(route('admin.replenishment.inbound.receive', $delivery->id))->assertNotFound();
        $this->delete(route('admin.replenishment.inbound.destroy', $delivery->id))->assertNotFound();
        $this->assertSame(0, $store->replenishmentItems()->count());

        [$operator] = $this->userWithStore(true);
        $this->actingAs($operator)->get(route('admin.replenishment.index'))->assertForbidden();
        $this->post(route('admin.replenishment.suppliers.store'), [])->assertForbidden();
    }

    public function test_csv_import_creates_and_replaces_sku_settings(): void
    {
        [$admin, $store] = $this->admin();
        $supplier = Supplier::factory()->for($store)->create(['name' => 'Acme', 'name_key' => 'acme']);
        ReplenishmentItem::factory()->for($store)->for($supplier)->create(['sku' => 'A', 'case_pack' => 3]);

        $this->actingAs($admin)->post(route('admin.replenishment.items.import'), ['file' => $this->csv("A,ACME,10,,,,\nB,Acme,,12,4,,")])->assertSessionHasNoErrors();

        $items = $store->replenishmentItems()->orderBy('sku')->get();
        $this->assertSame(['A', 'B'], $items->pluck('sku')->all());
        $this->assertSame([10, null], [$items[0]->minimum_quantity, $items[0]->case_pack]);
        $this->assertSame([12, 4], [$items[1]->case_pack, $items[1]->lead_time_days]);
    }

    #[DataProvider('invalidRows')]
    public function test_one_invalid_csv_row_saves_nothing(string $row): void
    {
        [$admin, $store] = $this->admin();
        Supplier::factory()->for($store)->create(['name' => 'Acme', 'name_key' => 'acme']);

        $this->actingAs($admin)->post(route('admin.replenishment.items.import'), ['file' => $this->csv("A,Acme,,,,,\n".$row)])->assertSessionHasErrors('file');

        $this->assertSame(0, $store->replenishmentItems()->count());
    }

    public static function invalidRows(): array
    {
        return ['unknown supplier' => ['B,Other,,,,,'], 'duplicate SKU' => ['A,Acme,,,,,'], 'zero case' => ['B,Acme,,0,,,'], 'missing column' => ['B,Acme']];
    }

    private function csv(string $rows): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('items.csv', "sku,supplier,minimum_quantity,case_pack,lead_time_days,safety_days,cover_days\n".$rows);
    }

    private function catalog(array $skus, bool $truncated = false): void
    {
        $variants = array_map(fn (string $sku): array => ['sku' => $sku, 'inventoryQuantity' => 0, 'inventoryPolicy' => 'DENY', 'inventoryItem' => ['tracked' => true]], $skus);
        $lines = array_map(fn (string $sku): array => ['sku' => $sku, 'quantity' => 30], array_values(array_unique($skus)));
        $this->mock(ShopifyCatalog::class)->shouldReceive('inventoryForecastCandidates')->andReturn(['products' => [['legacyResourceId' => '1', 'title' => 'Widget', 'variants' => $variants]], 'orders' => [['line_items' => $lines]], 'product_pages' => 1, 'order_pages' => 1, 'products_truncated' => false, 'orders_truncated' => $truncated]);
    }

    private function admin(): array
    {
        $user = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $user->stores()->attach($store);

        return [$user, $store];
    }

    public function test_inbound_stock_is_counted_up_to_and_including_the_arrival_deadline_across_a_month_end(): void
    {
        $settings = ['lead_time_days' => 5, 'safety_days' => 2, 'cover_days' => 23, 'minimum_quantity' => null, 'case_pack' => null];
        $inbound = array_map(fn (string $date, int $quantity): array => ['quantity' => $quantity, 'expected_on' => $date], ['2027-02-24', '2027-02-25', '2027-03-04', '2027-03-05'], [1, 2, 4, 8]);

        $result = (new ReplenishmentCalculator)->calculate(31, 0, $settings, $inbound, '2027-02-25');

        $this->assertSame(['needed' => 31, 'inbound_counted' => 6, 'inbound_later' => 8, 'inbound_overdue' => 1, 'quantity' => 25], $result);
    }

    public function test_csv_import_accepts_a_byte_order_mark_from_spreadsheet_exports(): void
    {
        [$admin, $store] = $this->admin();
        Supplier::factory()->for($store)->create(['name' => 'Acme', 'name_key' => 'acme']);
        $file = UploadedFile::fake()->createWithContent('items.csv', "\xEF\xBB\xBFsku,supplier,minimum_quantity,case_pack,lead_time_days,safety_days,cover_days\nA,Acme,,,,,");

        $this->actingAs($admin)->post(route('admin.replenishment.items.import'), ['file' => $file])->assertSessionHasNoErrors();

        $this->assertSame('A', $store->replenishmentItems()->sole()->sku);
    }

    #[DataProvider('unusableFiles')]
    public function test_an_unusable_csv_file_is_refused(string $content): void
    {
        [$admin, $store] = $this->admin();
        Supplier::factory()->for($store)->create(['name' => 'Acme', 'name_key' => 'acme']);

        $this->actingAs($admin)->post(route('admin.replenishment.items.import'), ['file' => UploadedFile::fake()->createWithContent('items.csv', $content)])->assertSessionHasErrors('file');

        $this->assertSame(0, $store->replenishmentItems()->count());
    }

    public static function unusableFiles(): array
    {
        $header = "sku,supplier,minimum_quantity,case_pack,lead_time_days,safety_days,cover_days\n";

        return ['header only' => [$header], 'wrong columns' => ["sku,supplier\nA,Acme"], 'not UTF-8' => [$header."\xC0\xE0,Acme,,,,,"]];
    }
}
