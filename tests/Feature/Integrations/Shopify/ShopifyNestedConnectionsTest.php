<?php

namespace Tests\Feature\Integrations\Shopify;

use App\Integrations\Shopify\Exceptions\ShopifyGraphqlException;
use App\Integrations\Shopify\ShopifyNestedConnections;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsShopifyClients;
use Tests\TestCase;

class ShopifyNestedConnectionsTest extends TestCase
{
    use BuildsShopifyClients;

    private const string ENDPOINT = 'https://acme.myshopify.com/admin/api/2026-10/graphql.json';

    public function test_an_order_without_a_line_item_selection_is_returned_unchanged_without_a_request(): void
    {
        $order = ['id' => 'gid://shopify/Order/1', 'name' => '#1001'];

        $this->assertSame($order, $this->connections()->completeLineItems($this->store(), $order));
        Http::assertNothingSent();
    }

    public function test_a_single_page_of_line_items_is_returned_without_a_request(): void
    {
        $order = $this->order([['sku' => 'A']], false);

        $this->assertSame($order, $this->connections()->completeLineItems($this->store(), $order));
        Http::assertNothingSent();
    }

    public function test_remaining_line_item_pages_are_appended_in_order(): void
    {
        Http::fake([self::ENDPOINT => Http::sequence()
            ->push(['data' => ['order' => ['lineItems' => ['nodes' => [['sku' => 'B']], 'pageInfo' => ['hasNextPage' => true, 'endCursor' => 'c2']]]]])
            ->push(['data' => ['order' => ['lineItems' => ['nodes' => [['sku' => 'C']], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => 'c3']]]]])]);

        $order = $this->connections()->completeLineItems($this->store(), $this->order([['sku' => 'A']], true, 'c1'));

        $this->assertSame(['A', 'B', 'C'], array_column($order['lineItems']['nodes'], 'sku'));
        $this->assertFalse($order['lineItems']['pageInfo']['hasNextPage']);
        $cursors = [];
        Http::assertSent(function (Request $request) use (&$cursors): bool {
            $cursors[] = $request['variables'];

            return true;
        });
        $this->assertSame([['id' => 'gid://shopify/Order/1', 'after' => 'c1'], ['id' => 'gid://shopify/Order/1', 'after' => 'c2']], $cursors);
    }

    public function test_line_item_pagination_stops_with_an_error_after_twenty_pages(): void
    {
        $page = 1;
        Http::fake([self::ENDPOINT => function () use (&$page) {
            $page++;

            return Http::response(['data' => ['order' => ['lineItems' => ['nodes' => [['sku' => 'S'.$page]], 'pageInfo' => ['hasNextPage' => true, 'endCursor' => 'c'.$page]]]]]);
        }]);

        try {
            $this->connections()->completeLineItems($this->store(), $this->order([['sku' => 'A']], true, 'c1'));
            $this->fail('Unbounded line item pagination must stop.');
        } catch (ShopifyGraphqlException $exception) {
            $this->assertSame('Shopify line item pagination exceeded its page limit.', $exception->getMessage());
        }
        Http::assertSentCount(19);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function malformedLineItemOrders(): array
    {
        return [
            'connection is not a map' => [['id' => 'gid://shopify/Order/1', 'lineItems' => null]],
            'missing page info' => [['id' => 'gid://shopify/Order/1', 'lineItems' => ['nodes' => []]]],
            'page flag not boolean' => [['id' => 'gid://shopify/Order/1', 'lineItems' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => 'false']]]],
            'line that is not a map' => [['id' => 'gid://shopify/Order/1', 'lineItems' => ['nodes' => ['A'], 'pageInfo' => ['hasNextPage' => false]]]],
            'next page without a cursor' => [['id' => 'gid://shopify/Order/1', 'lineItems' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => true, 'endCursor' => '']]]],
            'next page without an order id' => [['lineItems' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => true, 'endCursor' => 'c1']]]],
        ];
    }

    /** @param array<string, mixed> $order */
    #[DataProvider('malformedLineItemOrders')]
    public function test_a_malformed_line_item_connection_is_rejected_without_a_request(array $order): void
    {
        $this->expectException(ShopifyGraphqlException::class);

        try {
            $this->connections()->completeLineItems($this->store(), $order);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_a_malformed_follow_up_line_item_page_is_rejected(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['data' => ['order' => null]])]);

        $this->expectException(ShopifyGraphqlException::class);
        $this->expectExceptionMessage('Shopify line items returned an unexpected response shape.');

        $this->connections()->completeLineItems($this->store(), $this->order([['sku' => 'A']], true, 'c1'));
    }

    public function test_product_variants_are_flattened_across_pages(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['data' => ['product' => ['variants' => ['nodes' => [['sku' => 'V2']], 'pageInfo' => ['hasNextPage' => false]]]]])]);

        $product = $this->connections()->completeProductVariants($this->store(), [
            'id' => 'gid://shopify/Product/9', 'title' => 'Shirt',
            'variants' => ['nodes' => [['sku' => 'V1']], 'pageInfo' => ['hasNextPage' => true, 'endCursor' => 'v1']],
        ]);

        $this->assertSame(['id' => 'gid://shopify/Product/9', 'title' => 'Shirt', 'variants' => [['sku' => 'V1'], ['sku' => 'V2']]], $product);
        Http::assertSent(fn (Request $request): bool => $request['variables'] === ['id' => 'gid://shopify/Product/9', 'after' => 'v1']);
    }

    public function test_a_product_without_variants_becomes_an_empty_list(): void
    {
        $product = $this->connections()->completeProductVariants($this->store(), ['id' => 'gid://shopify/Product/9', 'variants' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => false]]]);

        $this->assertSame([], $product['variants']);
    }

    public function test_a_variant_page_repeating_its_cursor_is_rejected(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['data' => ['product' => ['variants' => ['nodes' => [['sku' => 'V2']], 'pageInfo' => ['hasNextPage' => true, 'endCursor' => 'v1']]]]])]);

        $this->expectException(ShopifyGraphqlException::class);

        $this->connections()->completeProductVariants($this->store(), [
            'id' => 'gid://shopify/Product/9',
            'variants' => ['nodes' => [['sku' => 'V1']], 'pageInfo' => ['hasNextPage' => true, 'endCursor' => 'v1']],
        ]);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function incompleteProducts(): array
    {
        return [
            'no variants' => [['id' => 'gid://shopify/Product/9']],
            'variants without page info' => [['id' => 'gid://shopify/Product/9', 'variants' => ['nodes' => []]]],
            'next page without a cursor' => [['id' => 'gid://shopify/Product/9', 'variants' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => true]]]],
            'next page without a product id' => [['variants' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => true, 'endCursor' => 'v1']]]],
        ];
    }

    /** @param array<string, mixed> $product */
    #[DataProvider('incompleteProducts')]
    public function test_a_product_whose_variants_cannot_be_completed_is_rejected(array $product): void
    {
        $this->expectException(ShopifyGraphqlException::class);

        $this->connections()->completeProductVariants($this->store(), $product);
    }

    private function connections(): ShopifyNestedConnections
    {
        return app(ShopifyNestedConnections::class);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function order(array $lines, bool $hasNextPage, ?string $cursor = null): array
    {
        return ['id' => 'gid://shopify/Order/1', 'lineItems' => ['nodes' => $lines, 'pageInfo' => ['hasNextPage' => $hasNextPage, 'endCursor' => $cursor]]];
    }
}
