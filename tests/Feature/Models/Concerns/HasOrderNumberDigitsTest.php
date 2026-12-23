<?php

namespace Tests\Feature\Models\Concerns;

use App\Models\PushLog;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class HasOrderNumberDigitsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_saving_stores_only_the_digits_of_the_order_number(): void
    {
        $log = $this->log(Store::factory()->create(), 'SO-10-01');

        $this->assertSame('1001', $log->fresh()->order_number_digits);
    }

    public function test_changing_the_order_number_refreshes_its_digits(): void
    {
        $log = $this->log(Store::factory()->create(), '#1001');

        $log->update(['order_number' => 'A-2002']);

        $this->assertSame('2002', $log->fresh()->order_number_digits);
    }

    public function test_digits_are_cut_to_the_indexed_length(): void
    {
        $this->assertSame(str_repeat('9', 64), PushLog::orderNumberDigits(str_repeat('9', 70)));
    }

    public function test_an_order_number_without_digits_or_not_text_has_no_digits(): void
    {
        $this->assertSame('', PushLog::orderNumberDigits('ABC-'));
        $this->assertSame('', PushLog::orderNumberDigits(null));
        $this->assertSame('', PushLog::orderNumberDigits(['1001']));
        $this->assertSame('1001', PushLog::orderNumberDigits(1001));
    }

    public function test_search_matches_numbers_containing_the_digits_and_numbers_contained_in_them(): void
    {
        $store = Store::factory()->create();
        $this->log($store, 'SO-10-01');
        $this->log($store, '#91001');
        $this->log($store, '#100');
        $this->log($store, '#2002');
        $this->log($store, 'NO-DIGITS');

        $matched = $store->pushLogs()->whereOrderNumberDigitsOverlap('1001')->orderBy('order_number')->pluck('order_number')->all();

        $this->assertSame(['#100', '#91001', 'SO-10-01'], $matched);
    }

    public function test_search_never_returns_another_stores_rows_through_the_store_relation(): void
    {
        $store = Store::factory()->create();
        $this->log(Store::factory()->create(), '#1001');

        $this->assertSame(0, $store->pushLogs()->whereOrderNumberDigitsOverlap('1001')->count());
    }

    private function log(Store $store, string $orderNumber): PushLog
    {
        return $store->pushLogs()->create(['order_number' => $orderNumber, 'shopify_id' => '1', 'pushed_at' => now()]);
    }
}
