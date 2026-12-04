<?php

namespace App\Integrations\ShipStation;

use App\Domain\Orders\PhoneNumberValidator;
use App\Integrations\Concerns\ConfiguresIntegrationRequests;
use App\Integrations\Concerns\RetriesTransientRequests;
use App\Integrations\Exceptions\UnexpectedResponse;
use App\Integrations\IntegrationThrottle;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Sleep;
use SensitiveParameter;
use Throwable;

class ShipStationClient implements ShipStationClientContract
{
    private const string BASE_URL = 'https://ssapi.shipstation.com';

    private const int PAGE_SIZE = 500;

    /** ShipStation API V1 reads and returns every date-time in Pacific time. */
    private const string API_TIMEZONE = 'America/Los_Angeles';

    use ConfiguresIntegrationRequests;
    use RetriesTransientRequests;

    public function __construct(
        #[SensitiveParameter] private readonly string $apiKey,
        #[SensitiveParameter] private readonly string $apiSecret,
        private readonly PhoneNumberValidator $phones = new PhoneNumberValidator,
        private readonly string $shopTimezone = 'UTC',
        private readonly ?int $storeId = null,
    ) {}

    /** @return list<array<string, mixed>> */
    public function webhookSubscriptions(): array
    {
        return $this->items($this->get('/webhooks', []), 'webhooks');
    }

    public function subscribeWebhook(string $url, string $topic, int $storeId): int
    {
        $payload = $this->post('/webhooks/subscribe', ['target_url' => $url, 'event' => $topic, 'store_id' => $storeId, 'friendly_name' => 'Shopify Ops '.$topic]);
        $id = filter_var($payload['WebHookID'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new UnexpectedResponse('ShipStation did not confirm the webhook subscription.');
        }

        return $id;
    }

    public function unsubscribeWebhook(int $id): void
    {
        $response = $this->request()->delete('/webhooks/'.$id);
        if ($response->status() === 404) {
            return;
        }
        $this->checkedResponse($response);
        if ($response->json('success') !== true) {
            throw new UnexpectedResponse('ShipStation did not confirm webhook removal.');
        }
    }

    public function webhookResource(string $url, string $topic, int $storeId): array
    {
        $resource = (new WebhookResourceUrl)->parse($url, $topic, $storeId);

        return $this->paginate($resource['path'], $resource['query'], $topic === 'SHIP_NOTIFY' ? 'shipments' : 'orders', confirmPages: true, maximumPages: 20);
    }

    public function recentMonitoringShipments(int $storeId, string $since): array
    {
        return $this->paginate('/shipments', ['storeId' => $storeId, 'createDateStart' => $since, 'includeShipmentItems' => 'true'], 'shipments', confirmPages: true, maximumPages: 20);
    }

    public function customsProducts(): array
    {
        $products = [];
        $seen = [];
        $page = 1;
        do {
            $payload = $this->get('/products', ['showInactive' => 'false', 'pageSize' => 500, 'page' => $page]);
            if (! is_int($payload['pages'] ?? null) || $payload['pages'] < 0 || ! is_array($payload['products'] ?? null)) {
                throw new UnexpectedResponse('ShipStation could not confirm customs product coverage.');
            }
            foreach ($this->items($payload, 'products') as $product) {
                $id = $product['productId'] ?? null;
                if (! is_scalar($id) || ! ctype_digit((string) $id) || (int) $id < 1) {
                    throw new UnexpectedResponse('ShipStation returned an invalid customs product identity.');
                }
                if (isset($seen[(string) $id])) {
                    if ($seen[(string) $id] !== $product) {
                        throw new UnexpectedResponse('ShipStation customs product changed during pagination.');
                    }

                    continue;
                }
                $seen[(string) $id] = $product;
                $products[] = $product;
            }
            $pages = max(1, $payload['pages']);
            $page++;
        } while ($page <= $pages && $page <= 20);

        return ['products' => $products, 'pages' => $page - 1, 'truncated' => $page <= $pages];
    }

    public function getOrder(int $orderId): array
    {
        return $this->get('/orders/'.$orderId, []);
    }

    public function updateOrder(array $payload): array
    {
        return $this->post('/orders/createorder', $payload);
    }

    public function holdOrder(int $orderId, string $holdUntil): void
    {
        $result = $this->post('/orders/holduntil', ['orderId' => $orderId, 'holdUntilDate' => $holdUntil]);
        if (($result['success'] ?? false) !== true) {
            throw new UnexpectedResponse('ShipStation did not confirm the order action.');
        }
    }

    public function restoreOrder(int $orderId): void
    {
        $result = $this->post('/orders/restorefromhold', ['orderId' => $orderId]);
        if (($result['success'] ?? false) !== true) {
            throw new UnexpectedResponse('ShipStation did not confirm the order action.');
        }
    }

    public function addOrderTag(int $orderId, int $tagId): void
    {
        $result = $this->post('/orders/addtag', ['orderId' => $orderId, 'tagId' => $tagId]);
        if (($result['success'] ?? false) !== true) {
            throw new UnexpectedResponse('ShipStation did not confirm the order action.');
        }
    }

    public function refreshStore(int $storeId): void
    {
        $response = $this->request()->post('/stores/refreshstore?storeId='.$storeId);
        $this->checkedResponse($response);
        $this->pauseWhenRateLimitIsExhausted($response);
    }

    public function refreshStatus(int $storeId): array
    {
        $payload = $this->get('/stores/getrefreshstatus', ['storeId' => $storeId]);
        $reportedStore = $payload['storeId'] ?? null;
        if ($reportedStore !== null && (string) $reportedStore !== (string) $storeId) {
            throw new UnexpectedResponse('ShipStation returned the refresh status of a different store.');
        }
        $status = $payload['status'] ?? null;
        $date = $payload['refreshDate'] ?? null;

        return ['status' => is_scalar($status) && trim((string) $status) !== '' ? trim((string) $status) : null, 'refresh_date' => is_string($date) && trim($date) !== '' ? trim($date) : null];
    }

    public function getRates(array $request): array
    {
        $response = $this->request()->post('/shipments/getrates', $request);
        $this->checkedResponse($response);
        $this->pauseWhenRateLimitIsExhausted($response);
        $data = $response->json();
        if (! is_array($data) || ! array_is_list($data)) {
            throw new UnexpectedResponse('ShipStation returned invalid rates.');
        }
        $rates = [];
        $services = [];
        foreach ($data as $rate) {
            if (! is_array($rate) || ! is_string($rate['serviceCode'] ?? null) || trim($rate['serviceCode']) === '' || isset($services[$rate['serviceCode']])
                || (isset($rate['serviceName']) && ! is_string($rate['serviceName']))
                || ! is_numeric($rate['shipmentCost'] ?? null) || ! is_numeric($rate['otherCost'] ?? null)
                || ! is_finite((float) $rate['shipmentCost']) || ! is_finite((float) $rate['otherCost'])
                || ! is_finite((float) $rate['shipmentCost'] + (float) $rate['otherCost'])
                || (float) $rate['shipmentCost'] < 0 || (float) $rate['otherCost'] < 0) {
                throw new UnexpectedResponse('ShipStation returned an incomplete rate.');
            }
            $services[$rate['serviceCode']] = true;
            $rates[] = $rate;
        }

        return $rates;
    }

    public function getWarehouse(int $warehouseId): array
    {
        return $this->get('/warehouses/'.$warehouseId, []);
    }

    public function healthCheck(): void
    {
        $payload = $this->get('/orders', ['pageSize' => 1]);
        if (! is_array($payload['orders'] ?? null)) {
            throw new UnexpectedResponse('ShipStation returned an invalid orders collection.');
        }
        $this->items($payload, 'orders');
    }

    public function findByOrderNumber(string $orderNumber, ?int $shipStationStoreId = null): array
    {
        $filters = ['orderNumber' => $orderNumber];
        if ($shipStationStoreId !== null) {
            $filters['storeId'] = $shipStationStoreId;
        }

        return $this->paginate('/orders', $filters, 'orders', confirmPages: true);
    }

    public function getOrderShipments(string $orderNumber, bool $includeItems = false): array
    {
        $filters = ['orderNumber' => $orderNumber];
        if ($includeItems) {
            $filters['includeShipmentItems'] = 'true';
        }

        return $this->paginate('/shipments', $filters, 'shipments', confirmPages: true);
    }

    public function getOrderCostShipments(int $orderId, int $storeId, string $startDate, string $endDate): array
    {
        $filters = ['orderId' => $orderId, 'storeId' => $storeId];
        $labels = $this->paginate('/shipments', $filters, 'shipments', confirmPages: true);
        $voided = $this->paginate('/shipments', [...$filters, 'voidDateStart' => $this->dayStart($startDate), 'voidDateEnd' => $this->dayEnd($endDate)], 'shipments', confirmPages: true);

        return [...$labels, ...$voided];
    }

    public function fetchAllOrders(string $startDate, string $endDate): array
    {
        $filters = [
            'createDateStart' => $this->dayStart($startDate),
            'createDateEnd' => $this->dayEnd($endDate),
            'sortBy' => 'OrderDate',
            'sortDir' => 'ASC',
        ];

        return $this->paginate('/orders', $filters, 'orders', confirmPages: true);
    }

    public function fetchAwaitingOrders(): array
    {
        return $this->paginate('/orders', [
            'orderStatus' => 'awaiting_shipment',
            'sortBy' => 'OrderDate',
            'sortDir' => 'ASC',
        ], 'orders', confirmPages: true);
    }

    public function fetchBacklogOrders(int $storeId): array
    {
        $orders = [];
        foreach (['awaiting_shipment', 'on_hold'] as $status) {
            $expectedPages = null;
            $expectedTotal = null;
            $statusCount = 0;
            for ($page = 1; $page <= ($expectedPages ?? 1); $page++) {
                $payload = $this->get('/orders', ['storeId' => $storeId, 'orderStatus' => $status, 'sortBy' => 'OrderDate', 'sortDir' => 'ASC', 'pageSize' => self::PAGE_SIZE, 'page' => $page]);
                $pages = $payload['pages'] ?? null;
                $total = $payload['total'] ?? null;
                if (! is_int($pages) || $pages < 0 || $pages > 20 || ($payload['page'] ?? null) !== $page || ! is_array($payload['orders'] ?? null)
                    || ! is_int($total) || $total < 0 || ($expectedTotal !== null && $total !== $expectedTotal)
                    || ($pages === 0 && $payload['orders'] !== []) || ($pages > 1 && $payload['orders'] === []) || ($expectedPages !== null && $pages !== $expectedPages)) {
                    throw new UnexpectedResponse('ShipStation could not confirm backlog pagination.');
                }
                $expectedPages = max(1, $pages);
                $expectedTotal = $total;
                foreach ($this->items($payload, 'orders') as $order) {
                    if ((string) ($order['advancedOptions']['storeId'] ?? '') !== (string) $storeId || ($order['orderStatus'] ?? null) !== $status) {
                        throw new UnexpectedResponse('ShipStation returned an unexpected backlog store or status.');
                    }
                    $orders[] = $order;
                    $statusCount++;
                }
            }
            if ($statusCount !== $expectedTotal) {
                throw new UnexpectedResponse('ShipStation returned an incomplete backlog count.');
            }
        }

        return $orders;
    }

    public function fetchActiveOrders(): array
    {
        $orders = [];
        foreach (['awaiting_payment', 'awaiting_shipment', 'on_hold'] as $status) {
            array_push($orders, ...$this->paginate('/orders', ['orderStatus' => $status, 'sortBy' => 'OrderDate', 'sortDir' => 'ASC'], 'orders', confirmPages: true));
        }

        return $orders;
    }

    public function fetchShipmentsByDate(string $startDate, string $endDate, ?int $storeId = null): array
    {
        $filters = [
            'shipDateStart' => $this->dayStart($startDate),
            'shipDateEnd' => $this->dayEnd($endDate),
            'sortBy' => 'ShipDate',
            'sortDir' => 'ASC',
        ];
        if ($storeId !== null) {
            if ($storeId < 1) {
                throw new \InvalidArgumentException('A positive ShipStation store number is required.');
            }
            $filters['storeId'] = $storeId;
        }

        return $this->paginate('/shipments', $filters, 'shipments', confirmPages: true, maximumPages: $storeId === null ? null : 20);
    }

    public function fetchVoidedShipments(string $startDate, string $endDate, ?int $storeId = null): array
    {
        $filters = [
            'voidDateStart' => $this->dayStart($startDate),
            'voidDateEnd' => $this->dayEnd($endDate),
        ];
        if ($storeId !== null) {
            if ($storeId < 1) {
                throw new \InvalidArgumentException('A positive ShipStation store number is required.');
            }
            $filters['storeId'] = $storeId;
        }

        return $this->paginate('/shipments', $filters, 'shipments', confirmPages: true, maximumPages: $storeId === null ? null : 20);
    }

    public function buildOrderPayload(array $shopifyOrder): array
    {
        $address = function (mixed $address): array {
            $address = is_array($address) ? $address : [];
            $name = trim(($address['first_name'] ?? '').' '.($address['last_name'] ?? ''));
            $country = $address['country_code'] ?? $address['country'] ?? null;
            $phone = $address['phone'] ?? null;

            return [
                'name' => $name !== '' ? $name : (is_scalar($address['name'] ?? null) ? (string) $address['name'] : ''),
                'company' => $address['company'] ?? null,
                'street1' => $address['address1'] ?? null,
                'street2' => $address['address2'] ?? null,
                'city' => $address['city'] ?? null,
                'state' => $address['province_code'] ?? $address['province'] ?? null,
                'postalCode' => $address['zip'] ?? null,
                'country' => $country,
                'phone' => is_string($phone) && is_string($country) ? ($this->phones->toE164($phone, $country) ?? $phone) : $phone,
            ];
        };

        $items = [];

        foreach (is_array($shopifyOrder['line_items'] ?? null) ? $shopifyOrder['line_items'] : [] as $lineItem) {
            if (! is_array($lineItem) || (int) ($lineItem['current_quantity'] ?? $lineItem['quantity'] ?? 1) <= 0) {
                continue;
            }

            $items[] = [
                'lineItemKey' => (string) ($lineItem['id'] ?? ''),
                'name' => $lineItem['title'] ?? '',
                'sku' => $lineItem['sku'] ?? null,
                'quantity' => (int) ($lineItem['current_quantity'] ?? $lineItem['quantity'] ?? 1),
                'unitPrice' => (float) ($lineItem['price'] ?? 0),
            ];
        }

        $shippingAmount = 0.0;

        foreach (is_array($shopifyOrder['shipping_lines'] ?? null) ? $shopifyOrder['shipping_lines'] : [] as $shippingLine) {
            $shippingAmount += is_array($shippingLine) ? (float) ($shippingLine['price'] ?? 0) : 0.0;
        }

        return [
            'orderKey' => (string) ($shopifyOrder['admin_graphql_api_id'] ?? $shopifyOrder['id'] ?? $shopifyOrder['order_number'] ?? $shopifyOrder['name'] ?? ''),
            'orderNumber' => (string) ($shopifyOrder['order_number'] ?? $shopifyOrder['name'] ?? ''),
            'orderDate' => $shopifyOrder['created_at'] ?? now()->toIso8601String(),
            'orderStatus' => 'awaiting_shipment',
            'customerEmail' => $shopifyOrder['email'] ?? null,
            'customerUsername' => $shopifyOrder['email'] ?? null,
            'billTo' => $address($shopifyOrder['billing_address'] ?? null),
            'shipTo' => $address($shopifyOrder['shipping_address'] ?? $shopifyOrder['billing_address'] ?? null),
            'items' => $items,
            'amountPaid' => (float) ($shopifyOrder['total_price'] ?? 0),
            'taxAmount' => (float) ($shopifyOrder['total_tax'] ?? 0),
            'shippingAmount' => $shippingAmount,
            'requestedShippingService' => implode(', ', array_unique(array_filter(array_map(fn (mixed $line): string => (string) ($line['title'] ?? ''), $shopifyOrder['shipping_lines'] ?? [])))),
        ];
    }

    public function createOrder(array $shopifyOrder): array
    {
        return $this->post('/orders/createorder', $this->buildOrderPayload($shopifyOrder));
    }

    /**
     * @param  array<string, scalar>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query): array
    {
        $response = $this->request()
            ->retry(
                $this->retryAttempts(),
                fn (int $attempt, mixed $exception): int => $this->retryDelayInMilliseconds($attempt, $exception),
                when: fn (?Throwable $exception, PendingRequest $request, ?string $method): bool => $exception !== null && $method === 'GET' && $this->isTransientFailure($exception),
                throw: false,
            )
            ->get($path, $query);
        $this->checkedResponse($response);
        $this->pauseWhenRateLimitIsExhausted($response);

        if (! $response->successful()) {
            throw new UnexpectedResponse('ShipStation returned an unexpected HTTP status.');
        }

        return $this->decode($response);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function post(string $path, array $body): array
    {
        // ponytail: no retry on POST — a retried createorder after a transient
        // failure risks creating the order twice; a failed push should surface
        // to the operator to retry manually, not double-create silently.
        $response = $this->request()->post($path, $body);
        $this->checkedResponse($response);
        $this->pauseWhenRateLimitIsExhausted($response);

        return $this->decode($response);
    }

    /**
     * ShipStation allows 40 requests per minute per API key; when a response says none are left,
     * wait for the window to reset instead of spending the next request on a 429.
     */
    private function pauseWhenRateLimitIsExhausted(Response $response): void
    {
        if (trim($response->header('X-Rate-Limit-Remaining')) !== '0') {
            return;
        }

        $seconds = $this->rateLimitWaitSeconds($response->header('X-Rate-Limit-Reset'));
        if ($seconds !== null) {
            Sleep::for($seconds)->seconds();
        }
    }

    /**
     * The first second of a calendar day in the shop's timezone, as ShipStation's Pacific time.
     */
    private function dayStart(string $date): string
    {
        return CarbonImmutable::parse($date, $this->shopTimezone)->startOfDay()->setTimezone(self::API_TIMEZONE)->format('Y-m-d H:i:s');
    }

    /**
     * The last second of a calendar day in the shop's timezone, as ShipStation's Pacific time.
     */
    private function dayEnd(string $date): string
    {
        return CarbonImmutable::parse($date, $this->shopTimezone)->endOfDay()->setTimezone(self::API_TIMEZONE)->format('Y-m-d H:i:s');
    }

    private function request(): PendingRequest
    {
        Context::add('store_id', $this->storeId);

        return $this->integrationRequest(self::BASE_URL)
            ->withBasicAuth($this->apiKey, $this->apiSecret)
            ->withoutRedirecting()
            ->beforeSending(fn () => app(IntegrationThrottle::class)->shipStation($this->apiKey));
    }

    /**
     * @param  array<string, scalar>  $filters
     * @return list<array<string, mixed>>
     */
    private function paginate(string $path, array $filters, string $itemsKey, bool $confirmPages = false, ?int $maximumPages = null): array
    {
        $items = [];
        $page = 1;
        $expectedPages = null;

        do {
            $payload = $this->get($path, [
                ...$filters,
                'pageSize' => self::PAGE_SIZE,
                'page' => $page,
            ]);
            if ($confirmPages && (! is_array($payload[$itemsKey] ?? null) || ! is_int($payload['pages'] ?? null) || $payload['pages'] < 0 || ($payload['pages'] === 0 && $payload[$itemsKey] !== []) || ($expectedPages !== null && $payload['pages'] !== $expectedPages))) {
                throw new UnexpectedResponse('ShipStation could not confirm pagination.');
            }
            $expectedPages = $payload['pages'] ?? null;
            $pageItems = $this->items($payload, $itemsKey);
            array_push($items, ...$pageItems);

            $totalPages = max(1, (int) ($payload['pages'] ?? 1));
            if ($maximumPages !== null && $totalPages > $maximumPages) {
                throw new UnexpectedResponse('ShipStation monitoring pagination exceeds the safe scan limit.');
            }
            $page++;
        } while ($page <= $totalPages);

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        $payload = $response->json();

        if (! is_array($payload)) {
            throw new UnexpectedResponse('ShipStation returned an invalid JSON payload.');
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function items(array $payload, string $key): array
    {
        $items = $payload[$key] ?? [];

        if (! is_array($items)) {
            throw new UnexpectedResponse("ShipStation returned an invalid {$key} collection.");
        }

        foreach ($items as $item) {
            if (! is_array($item)) {
                throw new UnexpectedResponse("ShipStation returned an invalid {$key} collection.");
            }
        }

        return array_values($items);
    }
}
