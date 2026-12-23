<?php

namespace App\Integrations\Shopify;

use App\Integrations\Shopify\Contracts\ShopifyCatalog;
use App\Models\Store;

class ShopifyCatalogClient implements ShopifyCatalog
{
    public function __construct(
        private readonly ShopifyGraphqlTransport $transport,
        private readonly ShopifyConnectionReader $connections,
        private readonly ShopifyNestedConnections $nestedConnections,
        private readonly ShopifyOrderNormalizer $orderNormalizer,
    ) {}

    /** @return array{products: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function productCompletenessCandidates(Store $store): array
    {
        return $this->catalogueCandidates($store, 'status:active');
    }

    /** @return array{products: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function skuDuplicatesCandidates(Store $store): array
    {
        return $this->catalogueCandidates($store, null);
    }

    /** @return array{products: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function inventoryOversellCandidates(Store $store): array
    {
        return $this->catalogueCandidates($store, 'status:active');
    }

    /** @return array{products: list<array<string, mixed>>, orders: list<array<string, mixed>>, product_pages: int, order_pages: int, products_truncated: bool, orders_truncated: bool} */
    public function inventoryAgingCandidates(Store $store, string $startDate, string $endDate): array
    {
        $products = $this->catalogueCandidates($store, 'status:active');
        $search = OrderSearch::anyStatus()->paidOrPartiallyPaid()->createdBetween($store, $startDate, $endDate);
        $orders = $this->connections->orderNodes($store, 'InventoryAgingOrders', $search, map: fn (array $node): array => $this->orderNormalizer->normalize($this->nestedConnections->completeLineItems($store, $node)));

        return ['products' => $products['products'], 'orders' => $orders['orders'], 'product_pages' => $products['pages'], 'order_pages' => $orders['pages'], 'products_truncated' => $products['truncated'], 'orders_truncated' => $orders['truncated']];
    }

    /** @return array{products: list<array<string, mixed>>, orders: list<array<string, mixed>>, product_pages: int, order_pages: int, products_truncated: bool, orders_truncated: bool} */
    public function inventoryForecastCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->inventoryAgingCandidates($store, $startDate, $endDate);
    }

    /** @return array{products: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function zombieProductsCandidates(Store $store): array
    {
        return $this->catalogueCandidates($store, 'status:active');
    }

    /** @return array{products: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function catalogQualityCandidates(Store $store): array
    {
        return $this->catalogueCandidates($store, 'status:active');
    }

    /** @return array{products: list<array<string, mixed>>, pages: int, truncated: bool} */
    private function catalogueCandidates(Store $store, ?string $search): array
    {
        $result = $this->transport->paginateGraphql($store, ShopifyQueries::get('CatalogueCandidates'), 'products', ['search' => $search], maxPages: 100);
        $products = [];

        foreach ($this->connections->nodes($result['edges'], 'CatalogueCandidates') as $node) {
            $products[] = $this->nestedConnections->completeProductVariants($store, $node);
        }

        return ['products' => $products, 'pages' => $result['pages'], 'truncated' => $result['truncated']];
    }
}
