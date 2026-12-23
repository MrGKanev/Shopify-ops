<?php

namespace Tests\Feature\Application\Orders;

use App\Application\Orders\LoadOperationalFields;
use App\Application\Orders\OperationalFieldExportColumns;
use App\Models\OperationalField;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class OperationalFieldExportColumnsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function storeWithFields(): Store
    {
        $store = Store::factory()->create();
        OperationalField::factory()->for($store)->create(['alias' => 'gift wrap']);
        OperationalField::factory()->for($store)->customField()->create(['alias' => 'carrier note']);

        return $store;
    }

    public function test_a_store_without_fields_adds_no_columns_and_reads_nothing(): void
    {
        $this->mock(LoadOperationalFields::class)->shouldNotReceive('handle');

        $columns = app(OperationalFieldExportColumns::class)->handle(Store::factory()->create(), ['1001']);

        $this->assertSame(['headers' => [], 'cells' => [], 'fallback' => []], $columns);
    }

    public function test_returns_value_and_status_columns_per_field_in_alias_order(): void
    {
        $store = $this->storeWithFields();
        $this->mock(LoadOperationalFields::class)->shouldReceive('handle')->once()->with($store, ['1001', '1002'])->andReturn(['rows' => [
            ['order' => '1001', 'items' => [], 'fields' => [
                ['alias' => 'carrier note', 'state' => 'present', 'value' => 'Leave at door'],
                ['alias' => 'gift wrap', 'state' => 'missing', 'value' => ''],
            ]],
        ]]);

        $columns = app(OperationalFieldExportColumns::class)->handle($store, ['1001', '1002']);

        $this->assertSame(['carrier note', 'carrier note (status)', 'gift wrap', 'gift wrap (status)'], $columns['headers']);
        $this->assertSame(['1001' => ['Leave at door', 'present', '', 'missing']], $columns['cells']);
        $this->assertSame(['', 'unreadable', '', 'unreadable'], $columns['fallback']);
    }

    public function test_order_numbers_are_deduplicated_blank_ones_dropped_and_capped(): void
    {
        $store = $this->storeWithFields();
        $numbers = array_map(strval(...), range(1, OperationalFieldExportColumns::MAX_ORDERS + 5));
        $expected = array_slice($numbers, 0, OperationalFieldExportColumns::MAX_ORDERS);
        $this->mock(LoadOperationalFields::class)->shouldReceive('handle')->once()->with($store, $expected)->andReturn(['rows' => []]);

        app(OperationalFieldExportColumns::class)->handle($store, ['', '1', '1', ...$numbers]);
    }

    public function test_only_blank_order_numbers_skip_the_lookup(): void
    {
        $store = $this->storeWithFields();
        $this->mock(LoadOperationalFields::class)->shouldNotReceive('handle');

        $columns = app(OperationalFieldExportColumns::class)->handle($store, ['', '']);

        $this->assertSame([], $columns['cells']);
        $this->assertCount(4, $columns['headers']);
    }

    public function test_a_failed_lookup_marks_every_order_unreadable_and_logs_a_warning(): void
    {
        $store = $this->storeWithFields();
        Log::spy();
        $this->mock(LoadOperationalFields::class)->shouldReceive('handle')->once()->andThrow(new RuntimeException('ShipStation is down'));

        $columns = app(OperationalFieldExportColumns::class)->handle($store, ['1001']);

        $this->assertSame([], $columns['cells']);
        $this->assertSame(['', 'unreadable', '', 'unreadable'], $columns['fallback']);
        Log::shouldHaveReceived('warning')->once()->with('Operational field export columns lookup failed.', ['exception_type' => RuntimeException::class]);
    }

    public function test_another_stores_fields_do_not_add_columns(): void
    {
        $store = $this->storeWithFields();
        OperationalField::factory()->create(['alias' => 'foreign field']);
        $this->mock(LoadOperationalFields::class)->shouldReceive('handle')->once()->andReturn(['rows' => []]);

        $columns = app(OperationalFieldExportColumns::class)->handle($store, ['1001']);

        $this->assertNotContains('foreign field', $columns['headers']);
        $this->assertCount(4, $columns['headers']);
    }
}
