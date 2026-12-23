<?php

namespace Tests\Feature\Integrations\ShipStation;

use App\Integrations\Exceptions\IntegrationException;
use App\Integrations\Exceptions\UnexpectedResponse;
use App\Integrations\ShipStation\ShipStationAccountClient;
use App\Integrations\ShipStation\ShipStationTransport;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShipStationAccountClientTest extends TestCase
{
    public function test_refresh_store_posts_the_store_number_once(): void
    {
        Http::fake(['https://ssapi.shipstation.com/stores/refreshstore*' => Http::response(['success' => true])]);

        $this->client()->refreshStore(42);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && parse_url($request->url(), PHP_URL_QUERY) === 'storeId=42');
        Http::assertSentCount(1);
    }

    public function test_refresh_store_waits_when_the_rate_limit_is_spent(): void
    {
        Http::fake(['https://ssapi.shipstation.com/stores/refreshstore*' => Http::response(['success' => true], 200, ['X-Rate-Limit-Remaining' => '0', 'X-Rate-Limit-Reset' => '9'])]);

        $this->client()->refreshStore(42);

        Sleep::assertSequence([Sleep::for(9)->seconds()]);
    }

    public function test_refresh_store_rejection_is_reported(): void
    {
        Http::fake(['https://ssapi.shipstation.com/stores/refreshstore*' => Http::response(['message' => 'Unauthorized'], 401)]);

        $this->expectException(IntegrationException::class);

        $this->client()->refreshStore(42);
    }

    public function test_warehouse_is_read_by_id(): void
    {
        Http::fake(['https://ssapi.shipstation.com/warehouses/9' => Http::response(['warehouseId' => 9, 'warehouseName' => 'Main'])]);

        $this->assertSame(['warehouseId' => 9, 'warehouseName' => 'Main'], $this->client()->getWarehouse(9));
    }

    public function test_customs_products_reads_active_products_from_every_page(): void
    {
        Http::fake(['https://ssapi.shipstation.com/products*' => Http::sequence()
            ->push(['products' => [['productId' => 1, 'sku' => 'A']], 'pages' => 2])
            ->push(['products' => [['productId' => 2, 'sku' => 'B']], 'pages' => 2])]);

        $result = $this->client()->customsProducts();

        $this->assertSame(['products' => [['productId' => 1, 'sku' => 'A'], ['productId' => 2, 'sku' => 'B']], 'pages' => 2, 'truncated' => false], $result);
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['showInactive'] === 'false' && $query['pageSize'] === '500';
        });
    }

    public function test_customs_products_with_no_products_is_an_empty_complete_result(): void
    {
        Http::fake(['https://ssapi.shipstation.com/products*' => Http::response(['products' => [], 'pages' => 0])]);

        $this->assertSame(['products' => [], 'pages' => 1, 'truncated' => false], $this->client()->customsProducts());
    }

    public function test_customs_products_stop_at_twenty_pages_and_report_truncation(): void
    {
        Http::fake(['https://ssapi.shipstation.com/products*' => fn (Request $request) => Http::response(['products' => [['productId' => (int) $request['page'], 'sku' => 'S'.$request['page']]], 'pages' => 25])]);

        $result = $this->client()->customsProducts();

        $this->assertTrue($result['truncated']);
        $this->assertSame(20, $result['pages']);
        $this->assertCount(20, $result['products']);
        Http::assertSentCount(20);
    }

    public function test_a_product_repeated_unchanged_across_pages_is_kept_once(): void
    {
        Http::fake(['https://ssapi.shipstation.com/products*' => Http::sequence()
            ->push(['products' => [['productId' => 1, 'sku' => 'A']], 'pages' => 2])
            ->push(['products' => [['productId' => 1, 'sku' => 'A'], ['productId' => 2, 'sku' => 'B']], 'pages' => 2])]);

        $this->assertSame([1, 2], array_column($this->client()->customsProducts()['products'], 'productId'));
    }

    /** @return array<string, array{list<array<string, mixed>>, string}> */
    public static function untrustworthyCatalogs(): array
    {
        return [
            'missing page count' => [[['products' => []]], 'ShipStation could not confirm customs product coverage.'],
            'negative page count' => [[['products' => [], 'pages' => -1]], 'ShipStation could not confirm customs product coverage.'],
            'missing products' => [[['pages' => 1]], 'ShipStation could not confirm customs product coverage.'],
            'product without an id' => [[['products' => [['sku' => 'A']], 'pages' => 1]], 'ShipStation returned an invalid customs product identity.'],
            'product with a zero id' => [[['products' => [['productId' => 0]], 'pages' => 1]], 'ShipStation returned an invalid customs product identity.'],
            'product with a non-numeric id' => [[['products' => [['productId' => 'abc']], 'pages' => 1]], 'ShipStation returned an invalid customs product identity.'],
            'product changed between pages' => [[
                ['products' => [['productId' => 1, 'sku' => 'A']], 'pages' => 2],
                ['products' => [['productId' => 1, 'sku' => 'CHANGED']], 'pages' => 2],
            ], 'ShipStation customs product changed during pagination.'],
        ];
    }

    /** @param list<array<string, mixed>> $responses */
    #[DataProvider('untrustworthyCatalogs')]
    public function test_customs_products_fail_instead_of_returning_an_unverified_catalog(array $responses, string $message): void
    {
        $sequence = Http::sequence();
        foreach ($responses as $response) {
            $sequence->push($response);
        }
        Http::fake(['https://ssapi.shipstation.com/products*' => $sequence]);

        $this->expectException(UnexpectedResponse::class);
        $this->expectExceptionMessage($message);

        $this->client()->customsProducts();
    }

    private function client(): ShipStationAccountClient
    {
        return new ShipStationAccountClient(new ShipStationTransport('api-key', 'api-secret'));
    }
}
