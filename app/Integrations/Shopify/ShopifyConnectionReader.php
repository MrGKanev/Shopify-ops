<?php

namespace App\Integrations\Shopify;

use App\Integrations\Shopify\Exceptions\ShopifyGraphqlException;
use App\Models\Store;
use Closure;
use Generator;

/**
 * Shared reading of top-level Shopify connections: order pages mapped to report rows, edge validation and orders loaded by id.
 */
class ShopifyConnectionReader
{
    public function __construct(
        private readonly ShopifyGraphqlTransport $transport,
        private readonly ShopifyOrderNormalizer $orderNormalizer,
    ) {}

    /**
     * Pages through an `orders` connection, validating each edge and mapping its node to a report row.
     *
     * @param  string  $operation  The GraphQL document in resources/graphql/shopify; it receives `$search` and `$after`.
     * @param  (Closure(array<string, mixed>): (array<string, mixed>|null))|null  $map  Builds a row from a raw order node, or null to skip it; defaults to the normalized order.
     * @param  array<string, mixed>  $variables  Extra GraphQL variables sent after `search`.
     * @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool}
     */
    public function orderNodes(Store $store, string $operation, OrderSearch $search, int $maxPages = 100, ?Closure $map = null, array $variables = []): array
    {
        $result = $this->transport->paginateGraphql($store, ShopifyQueries::get($operation), 'orders', ['search' => $search->isEmpty() ? null : $search->toString(), ...$variables], $maxPages);
        $orders = [];

        foreach ($this->nodes($result['edges'], $operation) as $node) {
            $order = $map === null ? $this->orderNormalizer->normalize($node) : $map($node);

            if ($order !== null) {
                $orders[] = $order;
            }
        }

        return ['orders' => $orders, 'pages' => $result['pages'], 'truncated' => $result['truncated']];
    }

    /**
     * Yields each edge's node, failing on the first edge without one.
     *
     * @param  list<array<string, mixed>>  $edges
     * @return Generator<int, array<string, mixed>>
     */
    public function nodes(array $edges, string $operation): Generator
    {
        foreach ($edges as $edge) {
            if (! is_array($edge['node'] ?? null)) {
                throw new ShopifyGraphqlException([], "Shopify {$operation} returned an unexpected response shape.");
            }

            yield $edge['node'];
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listOfArrays(mixed $value, string $invalidMessage): array
    {
        if (! is_array($value) || ! array_is_list($value) || ! array_all($value, fn (mixed $item): bool => is_array($item))) {
            throw new ShopifyGraphqlException([], $invalidMessage);
        }

        /** @var list<array<string, mixed>> $value */
        return $value;
    }

    public function paidOrdersCreated(Store $store, string $startDate, string $endDate): OrderSearch
    {
        return OrderSearch::anyStatus()->paid()->createdBetween($store, $startDate, $endDate);
    }

    /**
     * Loads orders by legacy id through a `nodes(ids:)` document, keyed by the normalized order id.
     *
     * @param  list<int|string>  $ids
     * @return array<string, array<string, mixed>>
     */
    public function ordersByIds(Store $store, string $operation, array $ids): array
    {
        $orders = [];

        foreach (array_chunk($ids, 250) as $chunk) {
            $graphqlIds = array_map(fn (int|string $id): string => 'gid://shopify/Order/'.(string) $id, $chunk);
            $nodes = $this->transport->graphql($store, ShopifyQueries::get($operation), ['ids' => $graphqlIds])['data']['nodes'] ?? null;

            if (! is_array($nodes)) {
                throw new ShopifyGraphqlException([], "Shopify {$operation} returned an unexpected response shape.");
            }

            foreach ($nodes as $node) {
                if (! is_array($node)) {
                    throw new ShopifyGraphqlException([], "Shopify {$operation} returned an unexpected response shape.");
                }

                $order = $this->orderNormalizer->normalize($node);
                $id = (string) ($order['id'] ?? '');

                if ($id !== '') {
                    $orders[$id] = $order;
                }
            }
        }

        return $orders;
    }
}
