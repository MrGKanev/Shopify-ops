<?php

namespace App\Integrations\Shopify;

use App\Domain\Reports\Concerns\NormalizesText;
use App\Integrations\Shopify\Exceptions\ShopifyGraphqlException;
use App\Models\Store;
use InvalidArgumentException;

/**
 * Fulfillment-order reads behind the order contract: remaining shippable items, the shipment backlog and on-hold fulfillment orders.
 */
class ShopifyFulfillmentOrders
{
    use NormalizesText;

    public function __construct(
        private readonly ShopifyGraphqlTransport $transport,
        private readonly ShopifyConnectionReader $connections,
    ) {}

    /**
     * Remaining shippable SKU quantities per Shopify order, read from its fulfillment orders. Closed and cancelled fulfillment orders contribute nothing; an order whose fulfillment orders or lines could not be read completely is marked incomplete rather than guessed.
     *
     * @param  list<string>  $orderNumbers
     * @return array<string, list<array{id: string, cancelled: bool, complete: bool, has_fulfillment_orders: bool, remaining: array<string, int>, unidentified_lines: bool, address: array<string, string|null>}>>
     */
    public function preShipmentRemainingItems(Store $store, array $orderNumbers): array
    {
        $numbers = [];
        foreach ($orderNumbers as $orderNumber) {
            $clean = ltrim(trim($orderNumber), '#');
            if ($clean === '' || mb_strlen($clean) > 64 || preg_match('/\A[a-zA-Z0-9_-]+\z/', $clean) !== 1) {
                throw new InvalidArgumentException('A Shopify order number is invalid.');
            }
            $numbers[$clean] = true;
        }
        $result = array_fill_keys(array_keys($numbers), []);
        foreach (array_chunk(array_keys($numbers), 8) as $chunk) {
            $search = '('.implode(' OR ', array_map(fn (string $number): string => "name:{$number}", $chunk)).')';
            $orders = $this->transport->graphql($store, ShopifyQueries::get('PreShipmentRemainingItems'), ['search' => $search])['data']['orders'] ?? null;
            if (! is_array($orders) || ! is_array($orders['edges'] ?? null) || ! array_is_list($orders['edges']) || ($orders['pageInfo']['hasNextPage'] ?? true) !== false) {
                throw new ShopifyGraphqlException([], 'Shopify remaining-item lookup returned an unexpected or incomplete response.');
            }
            foreach ($this->connections->nodes($orders['edges'], 'PreShipmentRemainingItems') as $node) {
                $number = ltrim(trim((string) ($node['name'] ?? '')), '#');
                if (! array_key_exists($number, $result) || ! is_string($node['id'] ?? null)) {
                    continue;
                }
                if (($node['fulfillmentOrders']['pageInfo']['hasNextPage'] ?? null) === true) {
                    $node['fulfillmentOrders'] = $this->allFulfillmentOrders($store, $node['id']) ?? $node['fulfillmentOrders'];
                }
                $result[$number][] = $this->remainingItems($node);
            }
        }

        return $result;
    }

    /**
     * Re-reads every fulfillment order of a heavily split order. Returns null when they cannot all be read,
     * so the order stays incomplete.
     *
     * @return array{nodes: list<mixed>, pageInfo: array{hasNextPage: false}}|null
     */
    private function allFulfillmentOrders(Store $store, string $orderId): ?array
    {
        $nodes = [];
        $after = null;
        for ($page = 0; $page < 5; $page++) {
            $connection = $this->transport->graphql($store, ShopifyQueries::get('PreShipmentFulfillmentOrders'), ['id' => $orderId, 'after' => $after])['data']['order']['fulfillmentOrders'] ?? null;
            if (! is_array($connection) || ! is_array($connection['nodes'] ?? null)) {
                return null;
            }
            array_push($nodes, ...array_values($connection['nodes']));
            if (($connection['pageInfo']['hasNextPage'] ?? null) === false) {
                return ['nodes' => $nodes, 'pageInfo' => ['hasNextPage' => false]];
            }
            $next = $connection['pageInfo']['endCursor'] ?? null;
            if (! is_string($next) || $next === '' || $next === $after) {
                return null;
            }
            $after = $next;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array{id: string, cancelled: bool, complete: bool, has_fulfillment_orders: bool, remaining: array<string, int>, unidentified_lines: bool, address: array<string, string|null>}
     */
    private function remainingItems(array $node): array
    {
        $connection = $node['fulfillmentOrders'] ?? null;
        $complete = is_array($connection) && is_array($connection['nodes'] ?? null) && ($connection['pageInfo']['hasNextPage'] ?? true) === false;
        $fulfillmentOrders = $complete ? $connection['nodes'] : [];
        $remaining = [];
        $unidentified = false;
        foreach ($fulfillmentOrders as $fulfillmentOrder) {
            $lines = is_array($fulfillmentOrder) ? ($fulfillmentOrder['lineItems'] ?? null) : null;
            if (! is_array($lines) || ! is_array($lines['nodes'] ?? null) || ($lines['pageInfo']['hasNextPage'] ?? true) !== false) {
                $complete = false;

                continue;
            }
            if (in_array($fulfillmentOrder['status'] ?? null, ['CLOSED', 'CANCELLED'], true)) {
                continue;
            }
            // One order can mix shipping and collection; collected or in-store parts are never shipped by ShipStation.
            if (in_array($fulfillmentOrder['deliveryMethod']['methodType'] ?? null, ['PICK_UP', 'RETAIL', 'NONE'], true)) {
                continue;
            }
            foreach ($lines['nodes'] as $line) {
                if (! is_array($line) || ! is_int($line['remainingQuantity'] ?? null) || ($line['requiresShipping'] ?? true) !== true || $line['remainingQuantity'] === 0) {
                    continue;
                }
                $sku = mb_strtolower(trim((string) ($line['sku'] ?? '')));
                if ($sku === '') {
                    $unidentified = true;

                    continue;
                }
                $remaining[$sku] = ($remaining[$sku] ?? 0) + $line['remainingQuantity'];
            }
        }
        ksort($remaining);
        $address = is_array($node['shippingAddress'] ?? null) ? $node['shippingAddress'] : [];

        return [
            'id' => (string) $node['id'],
            'cancelled' => ($node['cancelledAt'] ?? null) !== null,
            'complete' => $complete,
            'has_fulfillment_orders' => $fulfillmentOrders !== [],
            'remaining' => $remaining,
            'unidentified_lines' => $unidentified,
            'address' => ['name' => $this->nullableText($address['name'] ?? null), 'company' => $this->nullableText($address['company'] ?? null), 'street_1' => $this->nullableText($address['address1'] ?? null), 'street_2' => $this->nullableText($address['address2'] ?? null), 'city' => $this->nullableText($address['city'] ?? null), 'state' => $this->nullableText($address['provinceCode'] ?? null), 'postal_code' => $this->nullableText($address['zip'] ?? null), 'country' => $this->nullableText($address['countryCodeV2'] ?? null), 'phone' => $this->nullableText($address['phone'] ?? null)],
        ];
    }

    /** @return array{fulfillment_orders: list<array<string, mixed>>, scopes: list<string>, pages: int, truncated: bool} */
    public function shipmentBacklogCandidates(Store $store): array
    {
        $access = $this->transport->graphql($store, ShopifyQueries::get('ShopifyBacklogAccess'));
        $grants = $access['data']['currentAppInstallation']['accessScopes'] ?? null;
        if (! is_array($grants) || ! array_is_list($grants)) {
            throw new ShopifyGraphqlException([], 'Shopify backlog access scopes could not be confirmed.');
        }
        $scopes = [];
        $hasFulfillmentAccess = false;
        foreach ($grants as $grant) {
            if (! is_array($grant) || ! is_string($grant['handle'] ?? null)) {
                throw new ShopifyGraphqlException([], 'Shopify backlog access scopes could not be confirmed.');
            }
            $scope = $grant['handle'];
            if (preg_match('/^(?:read|write)_(?:assigned|merchant_managed|third_party|marketplace)_fulfillment_orders$/D', $scope)) {
                $hasFulfillmentAccess = true;
                $scopes[] = $scope;
            } elseif (in_array($scope, ['read_orders', 'write_orders', 'read_all_orders'], true)) {
                $scopes[] = $scope;
            }
        }
        if (! $hasFulfillmentAccess) {
            throw new ShopifyGraphqlException([], 'Shopify fulfillment-order read access is required for backlog history.');
        }
        $scopes = array_values(array_unique($scopes));
        sort($scopes, SORT_STRING);
        $result = $this->transport->paginateGraphql($store, ShopifyQueries::get('ShopifyBacklogCandidates'), 'fulfillmentOrders', [], 100);
        if ($result['truncated']) {
            throw new ShopifyGraphqlException([], 'Shopify backlog pagination exceeded its page limit.');
        }
        $orders = [];
        foreach ($this->connections->nodes($result['edges'], 'ShopifyBacklogCandidates') as $node) {
            $id = $node['id'] ?? null;
            if (! is_string($id) || ! preg_match('~^gid://shopify/FulfillmentOrder/[1-9][0-9]*$~D', $id)) {
                throw new ShopifyGraphqlException([], 'Shopify backlog returned an invalid fulfillment order identity.');
            }
            $connection = $node['lineItems'] ?? null;
            $items = [];
            $cursors = [];
            $pages = 0;
            do {
                if (! is_array($connection) || ! is_array($connection['nodes'] ?? null) || ! array_is_list($connection['nodes']) || ! is_bool($connection['pageInfo']['hasNextPage'] ?? null)) {
                    throw new ShopifyGraphqlException([], 'Shopify backlog returned an invalid line item connection.');
                }
                $items = [...$items, ...$connection['nodes']];
                $pages++;
                if (! $connection['pageInfo']['hasNextPage']) {
                    break;
                }
                $cursor = $connection['pageInfo']['endCursor'] ?? null;
                if ($pages >= 20 || ! is_string($cursor) || $cursor === '' || isset($cursors[$cursor])) {
                    throw new ShopifyGraphqlException([], 'Shopify backlog line item pagination could not be completed.');
                }
                $cursors[$cursor] = true;
                $next = $this->transport->graphql($store, ShopifyQueries::get('ShopifyBacklogLineItems'), ['id' => $id, 'after' => $cursor])['data']['fulfillmentOrder'] ?? null;
                if (! is_array($next) || ($next['id'] ?? null) !== $id) {
                    throw new ShopifyGraphqlException([], 'Shopify backlog returned a different fulfillment order.');
                }
                $connection = $next['lineItems'] ?? null;
            } while (true);
            $node['lineItems'] = ['nodes' => $items, 'pageInfo' => ['hasNextPage' => false]];
            $orders[] = $node;
        }

        return ['fulfillment_orders' => $orders, 'scopes' => $scopes, 'pages' => $result['pages'], 'truncated' => false];
    }

    /** @return array{fulfillment_orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function onHoldFulfillmentCandidates(Store $store, string $startDate, string $endDate): array
    {
        $result = $this->transport->paginateGraphql($store, ShopifyQueries::get('OnHoldFulfillmentCandidates'), 'fulfillmentOrders', [], 100);
        $nodes = [];
        foreach ($this->connections->nodes($result['edges'], 'OnHoldFulfillmentCandidates') as $node) {
            $order = $node['order'] ?? null;
            if (! is_array($order)) {
                throw new ShopifyGraphqlException([], 'Shopify OnHoldFulfillmentCandidates returned an unexpected response shape.');
            }
            $orderDate = is_scalar($order['createdAt'] ?? null) ? substr((string) $order['createdAt'], 0, 10) : '';
            if ($orderDate >= $startDate && $orderDate <= $endDate) {
                $nodes[] = $node;
            }
        }

        return ['fulfillment_orders' => $nodes, 'pages' => $result['pages'], 'truncated' => $result['truncated']];
    }
}
