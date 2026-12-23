<?php

namespace Tests\Feature\Application\Orders;

use App\Application\Orders\LoadOrderForRemediation;
use App\Domain\Orders\RemediationUnavailable;
use App\Integrations\ShipStation\ShipStationClientFactory;
use App\Integrations\Shopify\Contracts\ShopifyOrders;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ShipStationFixtures;
use Tests\TestCase;

class LoadOrderForRemediationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const array SHOPIFY_ORDER = ['id' => 5001, 'name' => '#1001', 'admin_graphql_api_id' => 'gid://shopify/Order/5001'];

    private function store(string $storeNumber = '55'): Store
    {
        return Store::factory()->create(['store_number' => $storeNumber]);
    }

    /** @param list<array<string, mixed>> $results */
    private function shopifyReturns(Store $store, string $number, array $results): void
    {
        $this->mock(ShopifyOrders::class)->shouldReceive('findByOrderNumber')->once()->with($store, $number)->andReturn($results);
    }

    /** @return array<string, mixed> */
    private function shipStationOrder(int $orderId, string $number = '1001', string $storeId = '55', array $overrides = []): array
    {
        return ['orderId' => $orderId, 'orderNumber' => $number, 'orderKey' => 'other-key', 'advancedOptions' => ['storeId' => $storeId], ...$overrides];
    }

    private function recordPush(Store $store, string $shopifyId, string $shipStationId, string $status = 'success'): void
    {
        $store->pushLogs()->create(['order_number' => '1001', 'shopify_id' => $shopifyId, 'shipstation_order_id' => $shipStationId, 'pushed_at' => now(), 'status' => $status]);
    }

    public function test_shopify_lookup_returns_the_exact_order_among_partial_matches(): void
    {
        $store = $this->store();
        $this->shopifyReturns($store, '1001', [['id' => 9, 'name' => '#10010'], self::SHOPIFY_ORDER]);

        $this->assertSame(self::SHOPIFY_ORDER, app(LoadOrderForRemediation::class)->shopify($store, ' #1001 '));
    }

    public function test_shopify_lookup_also_matches_the_numeric_order_number(): void
    {
        $store = $this->store();
        $this->shopifyReturns($store, '1001', [['id' => 7, 'name' => 'EU-1001', 'order_number' => 1001]]);

        $this->assertSame(7, app(LoadOrderForRemediation::class)->shopify($store, '1001')['id']);
    }

    /** @return array<string, array{0: list<array<string, mixed>>}> */
    public static function unusableShopifyResults(): array
    {
        return [
            'no orders' => [[]],
            'only a partial match' => [[['id' => 9, 'name' => '#10010']]],
            'two exact matches' => [[['id' => 1, 'name' => '#1001'], ['id' => 2, 'name' => '1001']]],
            'match without an id' => [[['name' => '#1001']]],
        ];
    }

    /** @param list<array<string, mixed>> $results */
    #[DataProvider('unusableShopifyResults')]
    public function test_shopify_lookup_requires_exactly_one_identified_match(array $results): void
    {
        $store = $this->store();
        $this->shopifyReturns($store, '1001', $results);

        $this->expectException(RemediationUnavailable::class);
        $this->expectExceptionMessage('Exactly one matching Shopify order is required.');

        app(LoadOrderForRemediation::class)->shopify($store, '1001');
    }

    public function test_a_store_without_shipstation_credentials_cannot_be_remediated(): void
    {
        $store = $this->store();
        $this->mock(ShipStationClientFactory::class)->shouldReceive('forStore')->once()->andReturn(null);

        $this->expectException(RemediationUnavailable::class);
        $this->expectExceptionMessage('ShipStation credentials are required.');

        app(LoadOrderForRemediation::class)->client($store);
    }

    public function test_a_recorded_push_is_loaded_by_id_when_its_order_key_still_matches(): void
    {
        $store = $this->store();
        $this->recordPush($store, '5001', '777');
        $client = ShipStationFixtures::bindClient(store: $store);
        $target = $this->shipStationOrder(777, overrides: ['orderKey' => 'gid://shopify/Order/5001']);
        $client->shouldReceive('getOrder')->once()->with(777)->andReturn($target);
        $client->shouldNotReceive('findByOrderNumber');

        $this->assertSame($target, app(LoadOrderForRemediation::class)->shipStation($store, self::SHOPIFY_ORDER));
    }

    public function test_a_recorded_push_whose_order_key_changed_is_refused(): void
    {
        $store = $this->store();
        $this->recordPush($store, '5001', '777');
        ShipStationFixtures::bindClient(store: $store)->shouldReceive('getOrder')->once()->with(777)->andReturn($this->shipStationOrder(777));

        $this->expectException(RemediationUnavailable::class);
        $this->expectExceptionMessage('ShipStation order identity no longer matches the recorded push.');

        app(LoadOrderForRemediation::class)->shipStation($store, self::SHOPIFY_ORDER);
    }

    public function test_failed_pushes_and_other_stores_pushes_fall_back_to_the_order_number_search(): void
    {
        $store = $this->store();
        $this->recordPush($store, '5001', '777', 'failed');
        $this->recordPush($this->store(), '5001', '888');
        $client = ShipStationFixtures::bindClient(store: $store);
        $client->shouldReceive('findByOrderNumber')->once()->with('1001', 55)->andReturn([$this->shipStationOrder(901)]);
        $client->shouldReceive('getOrder')->once()->with(901)->andReturn($this->shipStationOrder(901));

        $this->assertSame(901, app(LoadOrderForRemediation::class)->shipStation($store, self::SHOPIFY_ORDER)['orderId']);
    }

    public function test_number_search_keeps_only_the_configured_shipstation_store(): void
    {
        $store = $this->store();
        $client = ShipStationFixtures::bindClient(store: $store);
        $client->shouldReceive('findByOrderNumber')->once()->andReturn([
            $this->shipStationOrder(900, storeId: '66'), $this->shipStationOrder(901), $this->shipStationOrder(902, '10010'),
        ]);
        $client->shouldReceive('getOrder')->once()->with(901)->andReturn($this->shipStationOrder(901));

        $this->assertSame(901, app(LoadOrderForRemediation::class)->shipStationByNumber($store, '#1001')['orderId']);
    }

    public function test_number_search_returns_null_when_shipstation_has_no_such_order(): void
    {
        $store = $this->store();
        ShipStationFixtures::bindClient(store: $store)->shouldReceive('findByOrderNumber')->once()->andReturn([$this->shipStationOrder(902, '10010')]);

        $this->assertNull(app(LoadOrderForRemediation::class)->shipStationByNumber($store, '1001'));
    }

    /** @return array<string, array{0: list<array<string, mixed>>}> */
    public static function ambiguousShipStationMatches(): array
    {
        return [
            'only in another shipstation store' => [[['orderId' => 900, 'orderNumber' => '1001', 'advancedOptions' => ['storeId' => '66']]]],
            'two in the configured store' => [[['orderId' => 901, 'orderNumber' => '1001', 'advancedOptions' => ['storeId' => '55']], ['orderId' => 902, 'orderNumber' => '#1001', 'advancedOptions' => ['storeId' => '55']]]],
            'match without an order id' => [[['orderNumber' => '1001', 'advancedOptions' => ['storeId' => '55']]]],
        ];
    }

    /** @param list<array<string, mixed>> $matches */
    #[DataProvider('ambiguousShipStationMatches')]
    public function test_number_search_requires_exactly_one_order_in_the_configured_store(array $matches): void
    {
        $store = $this->store();
        $client = ShipStationFixtures::bindClient(store: $store);
        $client->shouldReceive('findByOrderNumber')->once()->andReturn($matches);
        $client->shouldNotReceive('getOrder');

        $this->expectException(RemediationUnavailable::class);
        $this->expectExceptionMessage('Exactly one ShipStation order in the configured store is required.');

        app(LoadOrderForRemediation::class)->shipStationByNumber($store, '1001');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function changedIdentities(): array
    {
        return [
            'different order id' => [['orderId' => 999]],
            'moved to another store' => [['advancedOptions' => ['storeId' => '66']]],
            'renumbered' => [['orderNumber' => '1002']],
        ];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('changedIdentities')]
    public function test_an_order_whose_identity_changes_between_search_and_load_is_refused(array $change): void
    {
        $store = $this->store();
        $client = ShipStationFixtures::bindClient(store: $store);
        $client->shouldReceive('findByOrderNumber')->once()->andReturn([$this->shipStationOrder(901)]);
        $client->shouldReceive('getOrder')->once()->with(901)->andReturn([...$this->shipStationOrder(901), ...$change]);

        $this->expectException(RemediationUnavailable::class);
        $this->expectExceptionMessage('ShipStation order identity changed during lookup.');

        app(LoadOrderForRemediation::class)->shipStationByNumber($store, '1001');
    }

    /** @return array<string, array{0: string}> */
    public static function invalidStoreNumbers(): array
    {
        return ['zero' => ['0'], 'blank' => [''], 'not numeric' => ['store-55']];
    }

    #[DataProvider('invalidStoreNumbers')]
    public function test_number_search_requires_a_configured_shipstation_store_number(string $storeNumber): void
    {
        $store = $this->store($storeNumber);
        ShipStationFixtures::bindClient(store: $store)->shouldNotReceive('findByOrderNumber');

        $this->expectException(RemediationUnavailable::class);
        $this->expectExceptionMessage('Configure the ShipStation store number before changing imported orders.');

        app(LoadOrderForRemediation::class)->shipStationByNumber($store, '1001');
    }
}
