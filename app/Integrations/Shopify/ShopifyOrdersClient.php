<?php

namespace App\Integrations\Shopify;

use App\Domain\Reports\Concerns\NormalizesText;
use App\Integrations\Shopify\Contracts\ShopifyOrders;
use App\Integrations\Shopify\Exceptions\ShopifyGraphqlException;
use App\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

class ShopifyOrdersClient implements ShopifyOrders
{
    use NormalizesText;

    public const DEFINITIONS_CACHE_MINUTES = 60;

    public function __construct(
        private readonly ShopifyGraphqlTransport $transport,
        private readonly ShopifyConnectionReader $connections,
        private readonly ShopifyNestedConnections $nestedConnections,
        private readonly ShopifyFulfillmentOrders $fulfillmentOrders,
        private readonly ShopifyOrderNormalizer $orderNormalizer,
        private readonly ShopifyOrderEventNormalizer $orderEventNormalizer,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function findByOrderNumber(Store $store, string $orderNumber): array
    {
        $cleanOrderNumber = ltrim(trim($orderNumber), '#');

        if ($cleanOrderNumber === '' || preg_match('/\A[a-zA-Z0-9_-]+\z/', $cleanOrderNumber) !== 1) {
            throw new InvalidArgumentException('The Shopify order number is invalid.');
        }

        $result = $this->transport->graphql($store, ShopifyQueries::get('FindOrderByName'), ['query' => "name:{$cleanOrderNumber}"]);
        $edges = $result['data']['orders']['edges'] ?? null;

        if (! is_array($edges)) {
            throw new ShopifyGraphqlException([], 'Shopify order lookup returned an unexpected response shape.');
        }

        $orders = [];

        foreach ($edges as $edge) {
            if (! is_array($edge) || ! is_array($edge['node'] ?? null)) {
                throw new ShopifyGraphqlException([], 'Shopify order lookup returned an unexpected response shape.');
            }

            $orders[] = $this->orderNormalizer->normalize($this->nestedConnections->completeLineItems($store, $edge['node']));
        }

        return $orders;
    }

    /**
     * @param  list<mixed>  $orderNumbers
     * @return array<int|string, list<array<string, mixed>>>
     */
    public function findByOrderNumbers(Store $store, array $orderNumbers): array
    {
        return $this->ordersByNames($store, $orderNumbers, ShopifyQueries::get('FindOrdersByNames'));
    }

    /**
     * @param  list<mixed>  $orderNumbers
     * @return array<int|string, list<array<string, mixed>>>
     */
    public function deliveryEvidenceByOrderNumbers(Store $store, array $orderNumbers): array
    {
        return $this->ordersByNames($store, $orderNumbers, ShopifyQueries::get('DeliveryEvidenceByNames'));
    }

    /**
     * Looks up at most 50 orders by name with the given query document, keyed by order number without "#".
     *
     * @param  list<mixed>  $orderNumbers
     * @return array<int|string, list<array<string, mixed>>>
     */
    private function ordersByNames(Store $store, array $orderNumbers, string $document): array
    {
        $cleanOrderNumbers = [];

        foreach ($orderNumbers as $orderNumber) {
            if (! is_string($orderNumber)) {
                throw new InvalidArgumentException('Every Shopify order number must be a string.');
            }

            $cleanOrderNumber = ltrim(trim($orderNumber), '#');

            if ($cleanOrderNumber === '') {
                continue;
            }

            if (mb_strlen($cleanOrderNumber) > 64
                || preg_match('/\A[a-zA-Z0-9_-]+\z/', $cleanOrderNumber) !== 1) {
                throw new InvalidArgumentException('A Shopify order number is invalid.');
            }

            $cleanOrderNumbers[$cleanOrderNumber] = true;
        }

        if ($cleanOrderNumbers === []) {
            return [];
        }

        if (count($cleanOrderNumbers) > 50) {
            throw new InvalidArgumentException('Shopify batch lookup accepts at most 50 unique order numbers.');
        }

        $terms = array_map(fn (string $orderNumber): string => "name:{$orderNumber}", array_keys($cleanOrderNumbers));
        $page = $this->transport->paginateGraphql($store, $document, 'orders', ['query' => '('.implode(' OR ', $terms).')']);

        if ($page['truncated']) {
            throw new ShopifyGraphqlException([], 'Shopify batch order lookup exceeded its page limit.');
        }

        $ordersByNumber = array_fill_keys(array_keys($cleanOrderNumbers), []);

        foreach ($page['edges'] as $edge) {
            if (! is_array($edge['node'] ?? null) || ! is_string($edge['node']['name'] ?? null)) {
                throw new ShopifyGraphqlException([], 'Shopify batch order lookup returned an unexpected response shape.');
            }

            $cleanReturnedNumber = ltrim(trim($edge['node']['name']), '#');

            if (array_key_exists($cleanReturnedNumber, $ordersByNumber)) {
                $ordersByNumber[$cleanReturnedNumber][] = $this->orderNormalizer->normalize($edge['node']);
            }
        }

        return $ordersByNumber;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getOrderEvents(Store $store, string $orderId): array
    {
        $graphqlOrderId = $this->orderGid($orderId);

        return array_map(
            fn (array $node): array => $this->orderEventNormalizer->normalize($node, $graphqlOrderId),
            $this->nestedConnections->orderEvents($store, $graphqlOrderId),
        );
    }

    public function updateOrderNote(Store $store, string $orderId, string $note): void
    {
        $gid = $this->orderGid($orderId);
        $result = $this->transport->graphql($store, ShopifyQueries::get('UpdateOrderNote'), ['id' => $gid, 'note' => $note]);
        $userErrors = $result['data']['orderUpdate']['userErrors'] ?? null;

        if (! is_array($userErrors)) {
            throw new ShopifyGraphqlException([], 'Shopify orderUpdate returned an unexpected response shape.');
        }

        if ($userErrors !== []) {
            $messages = array_map(
                fn (mixed $error): string => is_array($error) && is_scalar($error['message'] ?? null) ? (string) $error['message'] : 'Unknown error',
                $userErrors,
            );
            throw new ShopifyGraphqlException([], 'Shopify orderUpdate error: '.implode('; ', $messages));
        }
        $updated = $result['data']['orderUpdate']['order'] ?? null;
        if (! is_array($updated) || ($updated['id'] ?? null) !== $gid || ! array_key_exists('note', $updated)
            || ($updated['note'] !== $note && ! ($note === '' && $updated['note'] === null))) {
            throw new ShopifyGraphqlException([], 'Shopify did not confirm the requested order note. Review the order before retrying.');
        }
    }

    /**
     * @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool}
     */
    public function searchOrdersByTag(Store $store, string $tag, ?string $startDate = null, ?string $endDate = null): array
    {
        return $this->connections->orderNodes($store, 'SearchOrdersByTag', OrderSearch::make()->tagged($tag)->createdBetween($store, $startDate, $endDate), 20);
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function highValueOrderCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->connections->orderNodes($store, 'HighValueOrderCandidates', OrderSearch::anyStatus()->paidOrPartiallyPaid()->unfulfilledOrPartial()->createdBetween($store, $startDate, $endDate), map: $this->stillToFulfill(...));
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function countryMismatchCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->connections->orderNodes($store, 'CountryMismatchCandidates', OrderSearch::anyStatus()->paidOrPartiallyPaid()->createdBetween($store, $startDate, $endDate));
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function fraudRiskCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->connections->orderNodes($store, 'FraudRiskCandidates', $this->connections->paidOrdersCreated($store, $startDate, $endDate));
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function emailCheckCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->connections->orderNodes($store, 'EmailCheckCandidates', $this->connections->paidOrdersCreated($store, $startDate, $endDate));
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function addressCheckCandidates(Store $store, string $startDate, string $endDate, bool $unfulfilledOnly): array
    {
        $search = $this->connections->paidOrdersCreated($store, $startDate, $endDate);

        return $this->connections->orderNodes($store, 'AddressCheckCandidates', $unfulfilledOnly ? $search->unfulfilled() : $search, map: function (array $node) use ($unfulfilledOnly): ?array {
            $order = $unfulfilledOnly ? $this->stillToFulfill($node) : $this->orderNormalizer->normalize($node);

            return $order === null ? null : [
                ...$order,
                'shipping_lines' => $this->connections->listOfArrays($node['shippingLines']['nodes'] ?? [], 'Shopify address check returned invalid shipping lines.'),
            ];
        });
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function discountAbuseCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->connections->orderNodes($store, 'DiscountAbuseCandidates', $this->connections->paidOrdersCreated($store, $startDate, $endDate), map: function (array $node): array {
            $applications = $this->connections->listOfArrays($node['discountApplications']['nodes'] ?? [], 'Shopify discount abuse report returned invalid discount applications.');
            $codes = array_filter($applications, fn (array $application): bool => ($application['__typename'] ?? '') === 'DiscountCodeApplication');

            return [
                ...$this->orderNormalizer->normalize($node),
                'discount_codes' => array_values(array_map(fn (array $application): array => ['code' => $this->text($application['code'] ?? null)], $codes)),
            ];
        });
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function sameIpCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->connections->orderNodes($store, 'SameIpCandidates', $this->connections->paidOrdersCreated($store, $startDate, $endDate), map: fn (array $node): array => [
            ...$this->orderNormalizer->normalize($node),
            'client_ip' => $this->text($node['clientIp'] ?? null),
        ]);
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function duplicateOrderCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->connections->orderNodes($store, 'DuplicateOrderCandidates', OrderSearch::created($store, $startDate, $endDate), 40);
    }

    /** @return list<array<string, mixed>> */
    public function orderMetafieldDefinitions(Store $store, bool $refresh = false): array
    {
        $key = "shopify:metafield-definitions:{$store->getKey()}";
        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addMinutes(self::DEFINITIONS_CACHE_MINUTES), fn (): array => $this->fetchOrderMetafieldDefinitions($store));
    }

    /** @return list<array<string, mixed>> */
    private function fetchOrderMetafieldDefinitions(Store $store): array
    {
        $edges = $this->transport->graphql($store, ShopifyQueries::get('OrderMetafieldDefinitions'))['data']['metafieldDefinitions']['edges'] ?? null;

        if (! is_array($edges) || ! array_is_list($edges)) {
            throw new ShopifyGraphqlException([], 'Shopify metafield definitions returned an unexpected response shape.');
        }

        return array_map(function (mixed $edge): array {
            if (! is_array($edge) || ! is_array($edge['node'] ?? null)) {
                throw new ShopifyGraphqlException([], 'Shopify metafield definitions returned an invalid definition.');
            }

            return $edge['node'];
        }, $edges);
    }

    /** @return array{orders: list<array<string, mixed>>, scanned: int, with_metafield: int, sample_values: list<string>, pages: int, truncated: bool} */
    public function searchOrdersByMetafield(Store $store, string $namespace, string $key, string $value, ?string $startDate, ?string $endDate): array
    {
        $scanned = $withMetafield = 0;
        $samples = [];
        $search = OrderSearch::created($store, $startDate ?: null, $endDate ?: null);
        $result = $this->connections->orderNodes($store, 'SearchOrdersByMetafield', $search, 10, function (array $node) use ($value, &$scanned, &$withMetafield, &$samples): ?array {
            $scanned++;
            $metafield = $node['metafield'] ?? null;
            if ($metafield !== null && ! is_array($metafield)) {
                throw new ShopifyGraphqlException([], 'Shopify metafield search returned an invalid metafield.');
            }
            $metafieldValue = is_scalar($metafield['value'] ?? null) ? (string) $metafield['value'] : null;
            if ($metafieldValue === null) {
                return null;
            }
            $withMetafield++;
            if (count($samples) < 5 && ! in_array($metafieldValue, $samples, true)) {
                $samples[] = $metafieldValue;
            }
            if ($value !== '' && mb_stripos($metafieldValue, $value) === false) {
                return null;
            }

            return [...$this->orderNormalizer->normalize($node), 'metafield' => ['value' => $metafieldValue, 'type' => is_scalar($metafield['type'] ?? null) ? (string) $metafield['type'] : '']];
        }, ['namespace' => $namespace, 'key' => $key]);

        return ['orders' => $result['orders'], 'scanned' => $scanned, 'with_metafield' => $withMetafield, 'sample_values' => $samples, 'pages' => $result['pages'], 'truncated' => $result['truncated']];
    }

    /**
     * @param  list<int|string>  $orderIds
     * @return array<string, list<array<string, mixed>>>
     */
    public function orderMetafields(Store $store, array $orderIds): array
    {
        $query = ShopifyQueries::get('OrderMetafields');
        $output = [];
        foreach (array_values(array_unique(array_map('strval', $orderIds))) as $id) {
            $output[$id] = [];
            $cursor = null;
            do {
                $result = $this->transport->graphql($store, $query, ['id' => str_starts_with($id, 'gid://') ? $id : "gid://shopify/Order/{$id}", 'after' => $cursor]);
                $connection = $result['data']['order']['metafields'] ?? null;
                if (! is_array($connection) || ! is_array($connection['nodes'] ?? null)) {
                    throw new ShopifyGraphqlException([], 'Shopify order metafields returned an unexpected response shape.');
                }
                foreach ($connection['nodes'] as $node) {
                    if (! is_array($node)) {
                        throw new ShopifyGraphqlException([], 'Shopify order metafields returned an invalid metafield.');
                    }
                    $metafieldId = is_scalar($node['id'] ?? null) ? (string) $node['id'] : '';
                    $output[$id][] = ['id' => ctype_digit(basename($metafieldId)) ? (int) basename($metafieldId) : 0, 'namespace' => $node['namespace'] ?? '', 'key' => $node['key'] ?? '', 'value' => $node['value'] ?? '', 'type' => $node['type'] ?? '', 'owner_id' => ctype_digit($id) ? (int) $id : $id, 'owner_resource' => 'order', 'created_at' => $node['createdAt'] ?? '', 'updated_at' => $node['updatedAt'] ?? '', 'admin_graphql_api_id' => $metafieldId];
                }
                $cursor = is_scalar($connection['pageInfo']['endCursor'] ?? null) ? (string) $connection['pageInfo']['endCursor'] : null;
            } while (($connection['pageInfo']['hasNextPage'] ?? false) && $cursor !== null);
        }

        return $output;
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function tagPolicyCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->connections->orderNodes($store, 'TagPolicyCandidates', $this->connections->paidOrdersCreated($store, $startDate, $endDate));
    }

    /**
     * Remaining shippable SKU quantities per Shopify order, read from its fulfillment orders.
     *
     * @param  list<string>  $orderNumbers
     * @return array<string, list<array{id: string, cancelled: bool, complete: bool, has_fulfillment_orders: bool, remaining: array<string, int>, unidentified_lines: bool, address: array<string, string|null>}>>
     */
    public function preShipmentRemainingItems(Store $store, array $orderNumbers): array
    {
        return $this->fulfillmentOrders->preShipmentRemainingItems($store, $orderNumbers);
    }

    /** @return array{fulfillment_orders: list<array<string, mixed>>, scopes: list<string>, pages: int, truncated: bool} */
    public function shipmentBacklogCandidates(Store $store): array
    {
        return $this->fulfillmentOrders->shipmentBacklogCandidates($store);
    }

    /** @return array{fulfillment_orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function onHoldFulfillmentCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->fulfillmentOrders->onHoldFulfillmentCandidates($store, $startDate, $endDate);
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function noteFlagCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->connections->orderNodes($store, 'NoteFlagCandidates', OrderSearch::anyStatus()->paid()->unfulfilled()->createdBetween($store, $startDate, $endDate), map: $this->stillToFulfill(...));
    }

    /**
     * Normalizes an order from an unfulfilled search, dropping orders Shopify reports as not requiring fulfillment (API 2026-10+).
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>|null
     */
    private function stillToFulfill(array $node): ?array
    {
        $order = $this->orderNormalizer->normalize($node);

        return $order['fulfillment_status'] === 'fulfillment_not_required' ? null : $order;
    }

    /** @return array{orders: list<array<string, mixed>>, scopes: list<string>, pages: int, truncated: bool} */
    public function shipmentArrivalCandidates(Store $store, string $startDate, string $endDate): array
    {
        $access = $this->transport->graphql($store, ShopifyQueries::get('ShopifyBacklogAccess'));
        $grants = $access['data']['currentAppInstallation']['accessScopes'] ?? null;
        if (! is_array($grants) || ! array_is_list($grants)) {
            throw new ShopifyGraphqlException([], 'Shopify order access coverage could not be confirmed.');
        }
        $scopes = [];
        foreach ($grants as $grant) {
            if (! is_array($grant) || ! is_string($grant['handle'] ?? null)) {
                throw new ShopifyGraphqlException([], 'Shopify order access coverage could not be confirmed.');
            }
            $scopes[] = $grant['handle'];
        }
        if (array_intersect($scopes, ['read_orders', 'write_orders']) === []) {
            throw new ShopifyGraphqlException([], 'Shopify order read access is required.');
        }
        if (CarbonImmutable::parse($startDate, $store->shopTimezone())->startOfDay()->utc()->lt(CarbonImmutable::now('UTC')->subDays(60)) && ! in_array('read_all_orders', $scopes, true)) {
            throw new ShopifyGraphqlException([], 'Full Shopify order history access is required for this period.');
        }
        sort($scopes, SORT_STRING);
        $result = $this->connections->orderNodes($store, 'ShipmentArrivalCandidates', OrderSearch::anyStatus()->createdBetween($store, $startDate, $endDate), map: fn (array $node): array => $node);

        return [...$result, 'scopes' => array_values(array_unique($scopes))];
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function fulfilledItemCandidates(Store $store, string $startDate): array
    {
        return $this->connections->orderNodes($store, 'FulfilledItemCandidates', OrderSearch::anyStatus()->updatedSince($store, $startDate));
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function shippingMarginCandidates(Store $store, string $startDate): array
    {
        return $this->connections->orderNodes($store, 'ShippingMarginCandidates', OrderSearch::anyStatus()->fulfilledOrPartial()->updatedSince($store, $startDate), map: function (array $node): array {
            $shippingLines = $this->connections->listOfArrays($node['shippingLines']['nodes'] ?? null, 'Shopify shipping margin report returned an unexpected response shape.');

            return [...$this->orderNormalizer->normalize($node), 'shipping_lines' => array_map(fn (array $line): array => [
                'title' => is_scalar($line['title'] ?? null) ? (string) $line['title'] : '',
                'price' => is_numeric($line['originalPriceSet']['shopMoney']['amount'] ?? null) ? (string) $line['originalPriceSet']['shopMoney']['amount'] : '0.00',
            ], $shippingLines)];
        });
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function fulfillmentSlaCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->connections->orderNodes($store, 'FulfillmentSlaCandidates', $this->connections->paidOrdersCreated($store, $startDate, $endDate), map: fn (array $node): array => $this->withShippingLines($node, 'Shopify fulfillment SLA report returned an unexpected response shape.'));
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function partialFulfillmentCandidates(Store $store, string $startDate, string $endDate): array
    {
        $search = OrderSearch::openStatus()->notRefunded()->partiallyFulfilled()->createdBetween($store, $startDate, $endDate);

        return $this->connections->orderNodes($store, 'PartialFulfillmentCandidates', $search, map: function (array $node): ?array {
            $order = $this->orderNormalizer->normalize($node);

            return $order['fulfillment_status'] === 'partial' ? $order : null;
        });
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function noTrackingCandidates(Store $store, string $startDate): array
    {
        return $this->connections->orderNodes($store, 'NoTrackingCandidates', OrderSearch::anyStatus()->updatedSince($store, $startDate), map: function (array $node): ?array {
            $order = $this->orderNormalizer->normalize($node);

            return in_array($order['fulfillment_status'], ['fulfilled', 'partial'], true) ? $order : null;
        });
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function itemMismatchCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->connections->orderNodes($store, 'ItemMismatchCandidates', OrderSearch::anyStatus()->createdBetween($store, $startDate, $endDate), map: fn (array $node): array => $this->withShippingLines($node, 'Shopify item mismatch report returned invalid shipping lines.'));
    }

    /** @return array{events: list<array<string, mixed>>, orders: array<string, array<string, mixed>>, pages: int, truncated: bool} */
    public function orderEditCandidates(Store $store, string $startDate, string $endDate): array
    {
        $page = $this->transport->paginateGraphql($store, ShopifyQueries::get('OrderEditEvents'), 'events', ['search' => OrderSearch::created($store, $startDate, $endDate)->toString()], 100);
        $events = $ids = [];
        foreach ($this->connections->nodes($page['edges'], 'OrderEditEvents') as $node) {
            $event = $this->orderEventNormalizer->normalize($node, '');
            $event['verb'] = mb_strtolower(is_scalar($node['action'] ?? null) ? (string) $node['action'] : '');
            $events[] = $event;
            if ($this->orderEventNormalizer->isOrderEditEvent($event) && is_int($event['subject_id']) && $event['subject_id'] > 0) {
                $ids[(string) $event['subject_id']] = true;
            }
        }

        return ['events' => $events, 'orders' => $this->connections->ordersByIds($store, 'EditedOrders', array_keys($ids)), 'pages' => $page['pages'], 'truncated' => $page['truncated']];
    }

    /** @return array{events: list<array<string, mixed>>, orders: array<string, array<string, mixed>>, pages: int, truncated: bool} */
    public function addressChangeCandidates(Store $store, string $startDate, string $endDate): array
    {
        $page = $this->transport->paginateGraphql($store, ShopifyQueries::get('AddressChangeEvents'), 'events', ['search' => OrderSearch::created($store, $startDate, $endDate)->toString()], 100);
        $events = $ids = [];
        foreach ($this->connections->nodes($page['edges'], 'AddressChangeEvents') as $node) {
            $event = $this->orderEventNormalizer->normalize($node, '');
            $haystack = mb_strtolower(trim((string) ($event['verb'] ?? '').' '.(string) ($event['message'] ?? '')));
            if (! str_contains($haystack, 'shipping address') && ! str_contains($haystack, 'address was') && ! str_contains($haystack, 'shipping_address')) {
                continue;
            }
            $events[] = $event;
            if (is_int($event['subject_id']) && $event['subject_id'] > 0) {
                $ids[(string) $event['subject_id']] = true;
            }
        }

        return ['events' => $events, 'orders' => $this->connections->ordersByIds($store, 'AddressChangedOrders', array_keys($ids)), 'pages' => $page['pages'], 'truncated' => $page['truncated']];
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function tagAuditCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->connections->orderNodes($store, 'TagAuditCandidates', OrderSearch::anyStatus()->createdBetween($store, $startDate, $endDate), map: fn (array $node): array => $node);
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function withShippingLines(array $node, string $invalidMessage): array
    {
        $shippingLines = $this->connections->listOfArrays($node['shippingLines']['nodes'] ?? null, $invalidMessage);

        return [...$this->orderNormalizer->normalize($node), 'shipping_lines' => $shippingLines];
    }

    private function orderGid(string $orderId): string
    {
        $orderId = trim($orderId);

        if (preg_match('/\Agid:\/\/shopify\/Order\/[0-9]+\z/', $orderId) === 1) {
            return $orderId;
        }

        if ($orderId === '' || ! ctype_digit($orderId)) {
            throw new InvalidArgumentException('The Shopify order ID is invalid.');
        }

        return "gid://shopify/Order/{$orderId}";
    }
}
