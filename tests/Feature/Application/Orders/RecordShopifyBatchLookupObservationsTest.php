<?php

namespace Tests\Feature\Application\Orders;

use App\Application\Orders\BatchLookupOrders;
use App\Application\Orders\RecordOrderObservation;
use App\Application\Orders\UseMetafields;
use App\Integrations\Shopify\Contracts\ShopifyOrders;
use App\Models\OrderObservation;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class RecordShopifyBatchLookupObservationsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const array ORDER = ['id' => 5001, 'name' => '#1001', 'financial_status' => 'paid', 'email' => 'buyer@example.com', 'shipping_address' => ['city' => 'Sofia']];

    public function test_batch_lookup_records_each_returned_shopify_order_without_personal_fields(): void
    {
        $store = Store::factory()->create();
        $this->mock(ShopifyOrders::class)->shouldReceive('findByOrderNumbers')->once()->with($store, ['1001', '1002'])
            ->andReturn(['1001' => [self::ORDER], '1002' => []]);

        app(BatchLookupOrders::class)->handle($store, ['1001', '1002'], 'shopify');

        $observation = OrderObservation::query()->sole();
        $this->assertSame($store->id, $observation->store_id);
        $this->assertSame('shopify_batch_lookup', $observation->source);
        $this->assertSame('1001', $observation->order_number);
        $this->assertSame('5001', $observation->shopify_id);
        $this->assertArrayNotHasKey('email', $observation->summary);
        $this->assertArrayNotHasKey('shipping_address', $observation->summary);
    }

    public function test_metafield_lookup_records_the_orders_it_found(): void
    {
        $store = Store::factory()->create();
        $shopify = $this->mock(ShopifyOrders::class);
        $shopify->shouldReceive('findByOrderNumbers')->once()->andReturn(['1001' => [self::ORDER]]);
        $shopify->shouldReceive('orderMetafields')->once()->andReturn([]);

        app(UseMetafields::class)->lookup($store, ['1001'], '');

        $this->assertSame(['shopify_batch_lookup'], OrderObservation::query()->pluck('source')->all());
    }

    public function test_unsaved_stores_are_not_recorded(): void
    {
        app(RecordOrderObservation::class)->batchLookup(Store::factory()->make(), ['1001' => [self::ORDER]]);

        $this->assertSame(0, OrderObservation::query()->count());
    }

    public function test_a_recording_failure_is_logged_and_does_not_break_the_lookup(): void
    {
        $store = Store::factory()->create();
        $this->mock(ShopifyOrders::class)->shouldReceive('findByOrderNumbers')->once()->andReturn(['1001' => [self::ORDER]]);
        OrderObservation::creating(fn (): never => throw new RuntimeException('database unavailable'));
        Log::spy();

        $result = app(BatchLookupOrders::class)->handle($store, ['1001'], 'shopify');

        $this->assertSame(1, $result->shopifyFoundCount);
        Log::shouldHaveReceived('warning')->once()->with('Shopify batch observations could not be saved.', ['store_id' => $store->id, 'exception_type' => RuntimeException::class]);
    }
}
