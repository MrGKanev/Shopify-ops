<?php

namespace Tests\Feature\Integrations\ShipStation;

use App\Integrations\Exceptions\IntegrationException;
use App\Integrations\Exceptions\UnexpectedResponse;
use App\Integrations\ShipStation\ShipStationClient;
use App\Integrations\ShipStation\ShipStationClientFactory;
use App\Models\Store;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShipStationClientTest extends TestCase
{
    public function test_health_check_rejects_a_response_without_an_orders_list(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/orders*' => Http::response([])]);

        $this->expectException(UnexpectedResponse::class);
        $this->client()->healthCheck();
    }

    public function test_order_and_shipment_lookups_read_every_page(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/orders*' => Http::sequence()
                ->push(['orders' => [['orderId' => 1]], 'pages' => 2])
                ->push(['orders' => [['orderId' => 2]], 'pages' => 2]),
            'https://ssapi.shipstation.com/shipments*' => Http::sequence()
                ->push(['shipments' => [['shipmentId' => 1]], 'pages' => 2])
                ->push(['shipments' => [['shipmentId' => 2]], 'pages' => 2]),
        ]);

        $this->assertSame([['orderId' => 1], ['orderId' => 2]], $this->client()->findByOrderNumber('1001', 42));
        $this->assertSame([['shipmentId' => 1], ['shipmentId' => 2]], $this->client()->getOrderShipments('1001', true));
        Http::assertSentCount(4);
    }

    public function test_unscoped_shipment_reads_reject_missing_page_count(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/shipments*' => Http::response(['shipments' => []])]);

        foreach (['fetchShipmentsByDate', 'fetchVoidedShipments'] as $method) {
            try {
                $this->client()->{$method}('2026-06-01', '2026-06-30');
                $this->fail('Missing pagination must be rejected.');
            } catch (UnexpectedResponse $exception) {
                $this->assertSame('ShipStation could not confirm pagination.', $exception->getMessage());
            }
        }
    }

    public function test_lookup_rejects_a_page_count_that_changes_between_pages(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/orders*' => Http::sequence()
            ->push(['orders' => [['orderId' => 1]], 'pages' => 2])
            ->push(['orders' => [], 'pages' => 1])]);

        $this->expectException(UnexpectedResponse::class);
        $this->client()->findByOrderNumber('1001');
    }

    public function test_health_check_uses_a_minimal_authenticated_orders_request(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/orders*' => Http::response(['orders' => []])]);

        $this->client()->healthCheck();

        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request->method() === 'GET'
                && $query === ['pageSize' => '1']
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('api-key:api-secret'));
        });
    }

    public function test_refresh_status_reads_the_reported_status_for_one_store_only(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/stores/getrefreshstatus*' => Http::response(['storeId' => 42, 'status' => ' Complete ', 'refreshDate' => '2026-10-28T10:00:00'])]);

        $status = $this->client()->refreshStatus(42);

        $this->assertSame(['status' => 'Complete', 'refresh_date' => '2026-10-28T10:00:00'], $status);
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request->method() === 'GET' && $query === ['storeId' => '42'];
        });
    }

    public function test_refresh_status_tolerates_missing_fields_but_rejects_another_store(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/stores/getrefreshstatus*' => Http::sequence()->push(['status' => ''])->push(['storeId' => 7, 'status' => 'Complete'])]);

        $this->assertSame(['status' => null, 'refresh_date' => null], $this->client()->refreshStatus(42));
        $this->expectException(UnexpectedResponse::class);
        $this->client()->refreshStatus(42);
    }

    public function test_order_lookup_returns_raw_orders_with_basic_auth_and_expected_query(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/orders*' => Http::response([
                'orders' => [
                    ['orderId' => 41, 'orderNumber' => '1001'],
                ],
                'pages' => 1,
            ]),
        ]);

        $orders = $this->client()->findByOrderNumber('1001');

        $this->assertSame([
            ['orderId' => 41, 'orderNumber' => '1001'],
        ], $orders);
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request->method() === 'GET'
                && parse_url($request->url(), PHP_URL_PATH) === '/orders'
                && $query === ['orderNumber' => '1001', 'pageSize' => '500', 'page' => '1']
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('api-key:api-secret'))
                && $request->hasHeader('Accept', 'application/json');
        });
    }

    public function test_order_shipments_lookup_returns_raw_shipments_with_expected_query(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/shipments*' => Http::response([
                'shipments' => [
                    ['shipmentId' => 72, 'trackingNumber' => '1Z999'],
                ],
                'pages' => 1,
            ]),
        ]);

        $shipments = $this->client()->getOrderShipments('1001');

        $this->assertSame([
            ['shipmentId' => 72, 'trackingNumber' => '1Z999'],
        ], $shipments);
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return parse_url($request->url(), PHP_URL_PATH) === '/shipments'
                && $query === ['orderNumber' => '1001', 'pageSize' => '500', 'page' => '1'];
        });
    }

    public function test_date_range_fetch_returns_orders_from_every_page_with_expected_filters(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/orders*' => Http::sequence()
                ->push(['orders' => [['orderId' => 1]], 'pages' => 2])
                ->push(['orders' => [['orderId' => 2]], 'pages' => 2]),
        ]);

        $orders = $this->client()->fetchAllOrders('2026-08-01', '2026-08-02');

        $this->assertSame([['orderId' => 1], ['orderId' => 2]], $orders);
        Http::assertSentCount(2);
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query === [
                'createDateStart' => '2026-07-31 17:00:00',
                'createDateEnd' => '2026-08-02 16:59:59',
                'sortBy' => 'OrderDate',
                'sortDir' => 'ASC',
                'pageSize' => '500',
                'page' => '1',
            ];
        });
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['page'] === '2';
        });
    }

    public function test_date_bounds_are_the_shops_calendar_days_sent_in_pacific_time(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/orders*' => Http::response(['orders' => [], 'pages' => 1])]);

        (new ShipStationClient('api-key', 'api-secret', shopTimezone: 'Europe/Sofia'))->fetchAllOrders('2026-10-24', '2026-10-25');

        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['createDateStart'] === '2026-10-23 14:00:00' && $query['createDateEnd'] === '2026-10-25 14:59:59';
        });
    }

    public function test_the_factory_uses_the_stores_recorded_timezone(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/orders*' => Http::response(['orders' => [], 'pages' => 1])]);
        $store = new Store(['shipstation_api_key' => 'key', 'shipstation_api_secret' => 'secret', 'shopify_timezone' => 'America/New_York']);

        app(ShipStationClientFactory::class)->forStore($store)?->fetchAllOrders('2026-08-01', '2026-08-01');

        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['createDateStart'] === '2026-07-31 21:00:00' && $query['createDateEnd'] === '2026-08-01 20:59:59';
        });
    }

    public function test_shipment_date_range_fetch_uses_ship_dates_and_paginates(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/shipments*' => Http::response(['shipments' => [['shipmentId' => 1]], 'pages' => 1])]);

        $this->assertSame([['shipmentId' => 1]], $this->client()->fetchShipmentsByDate('2026-06-01', '2026-06-30'));
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query === ['shipDateStart' => '2026-05-31 17:00:00', 'shipDateEnd' => '2026-06-30 16:59:59', 'sortBy' => 'ShipDate', 'sortDir' => 'ASC', 'pageSize' => '500', 'page' => '1'];
        });
    }

    public function test_store_scoped_shipment_fetch_sends_the_store_filter_and_requires_pagination_metadata(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/shipments*' => Http::sequence()
            ->push(['shipments' => [['shipmentId' => 1]], 'pages' => 1])
            ->push(['shipments' => []])]);
        $this->assertSame([['shipmentId' => 1]], $this->client()->fetchShipmentsByDate('2026-06-01', '2026-06-30', 42));
        Http::assertSent(fn (Request $request): bool => (string) $request['storeId'] === '42');

        $this->expectException(UnexpectedResponse::class);
        $this->client()->fetchShipmentsByDate('2026-06-01', '2026-06-30', 42);
    }

    public function test_store_scoped_shipment_fetch_rejects_a_scan_above_the_page_limit(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/shipments*' => Http::response(['shipments' => [], 'pages' => 21])]);

        $this->expectException(UnexpectedResponse::class);
        $this->client()->fetchShipmentsByDate('2026-06-01', '2026-06-30', 42);
    }

    public function test_store_scoped_voided_shipment_fetch_sends_the_store_and_documented_void_date_filters(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/shipments*' => Http::response(['shipments' => [['shipmentId' => 1]], 'pages' => 1])]);

        $this->assertSame([['shipmentId' => 1]], $this->client()->fetchVoidedShipments('2026-06-01', '2026-06-30', 42));

        Http::assertSent(fn (Request $request): bool => (string) $request['storeId'] === '42'
            && $request['voidDateStart'] === '2026-05-31 17:00:00'
            && $request['voidDateEnd'] === '2026-06-30 16:59:59'
            && ! isset($request['voidDate_start']) && ! isset($request['voidDate_end']));
    }

    public function test_store_scoped_voided_shipment_fetch_does_not_treat_missing_pagination_as_zero(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/shipments*' => Http::response(['shipments' => []])]);

        $this->expectException(UnexpectedResponse::class);
        $this->client()->fetchVoidedShipments('2026-06-01', '2026-06-30', 42);
    }

    public function test_voided_shipment_fetch_uses_void_dates_and_paginates(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/shipments*' => Http::sequence()
            ->push(['shipments' => [['shipmentId' => 1]], 'pages' => 2])
            ->push(['shipments' => [['shipmentId' => 2]], 'pages' => 2])]);

        $this->assertSame([['shipmentId' => 1], ['shipmentId' => 2]], $this->client()->fetchVoidedShipments('2026-06-01', '2026-06-30'));
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query === ['voidDateStart' => '2026-05-31 17:00:00', 'voidDateEnd' => '2026-06-30 16:59:59', 'pageSize' => '500', 'page' => '1'];
        });
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'page=2'));
    }

    public function test_awaiting_fetch_returns_every_page_with_expected_status_filter(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/orders*' => Http::sequence()
                ->push(['orders' => [['orderId' => 1]], 'pages' => 2])
                ->push(['orders' => [['orderId' => 2]], 'pages' => 2]),
        ]);

        $this->assertSame([['orderId' => 1], ['orderId' => 2]], $this->client()->fetchAwaitingOrders());
        Http::assertSentCount(2);
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query === [
                'orderStatus' => 'awaiting_shipment',
                'sortBy' => 'OrderDate',
                'sortDir' => 'ASC',
                'pageSize' => '500',
                'page' => '1',
            ];
        });
    }

    public function test_active_fetch_requests_all_three_active_statuses(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/orders*' => Http::sequence()->push(['orders' => [['orderId' => 1]], 'pages' => 1])->push(['orders' => [['orderId' => 2]], 'pages' => 1])->push(['orders' => [['orderId' => 3]], 'pages' => 1])]);

        $this->assertSame([1, 2, 3], array_column($this->client()->fetchActiveOrders(), 'orderId'));
        $statuses = [];
        Http::assertSent(function (Request $request) use (&$statuses): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $statuses[] = $query['orderStatus'] ?? '';

            return true;
        });
        $this->assertSame(['awaiting_payment', 'awaiting_shipment', 'on_hold'], $statuses);
    }

    public function test_401_response_throws_without_retrying(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/orders*' => Http::response([
                'message' => 'Unauthorized',
            ], 401),
        ]);

        try {
            $this->client()->findByOrderNumber('1001');
            $this->fail('Expected the ShipStation request to fail.');
        } catch (IntegrationException $exception) {
            $this->assertSame(401, $exception->status);
        }

        Http::assertSentCount(1);
    }

    public function test_429_response_is_retried_and_then_returns_orders(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/orders*' => Http::sequence()
                ->push(['message' => 'Too Many Requests'], 429)
                ->push(['orders' => [['orderId' => 91]], 'pages' => 1]),
        ]);
        Sleep::fake();

        $orders = $this->client()->findByOrderNumber('1001');

        $this->assertSame([['orderId' => 91]], $orders);
        Http::assertSentCount(2);
        Sleep::assertSleptTimes(1);
    }

    public function test_429_waits_for_the_rate_limit_window_shipstation_reports(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/orders*' => Http::sequence()
                ->push(['message' => 'Too Many Requests'], 429, ['X-Rate-Limit-Remaining' => '0', 'X-Rate-Limit-Reset' => '12'])
                ->push(['message' => 'Too Many Requests'], 429, ['Retry-After' => '500'])
                ->push(['orders' => [['orderId' => 91]], 'pages' => 1]),
        ]);
        Sleep::fake();

        $this->assertSame([['orderId' => 91]], $this->client()->findByOrderNumber('1001'));

        Sleep::assertSequence([Sleep::for(12)->seconds(), Sleep::for(60)->seconds()]);
    }

    public function test_an_exhausted_rate_limit_pauses_before_the_next_request(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/orders*' => Http::sequence()
                ->push(['orders' => [['orderId' => 1]], 'pages' => 2], 200, ['X-Rate-Limit-Remaining' => '0', 'X-Rate-Limit-Reset' => '7'])
                ->push(['orders' => [['orderId' => 2]], 'pages' => 2], 200, ['X-Rate-Limit-Remaining' => '38', 'X-Rate-Limit-Reset' => '50']),
        ]);
        Sleep::fake();

        $this->assertSame([['orderId' => 1], ['orderId' => 2]], $this->client()->fetchAwaitingOrders());

        Sleep::assertSequence([Sleep::for(7)->seconds()]);
    }

    public function test_500_response_is_retried_and_then_returns_orders(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/orders*' => Http::sequence()
                ->push(['message' => 'Unavailable'], 500)
                ->push(['orders' => [['orderId' => 92]], 'pages' => 1]),
        ]);
        Sleep::fake();

        $orders = $this->client()->findByOrderNumber('1001');

        $this->assertSame([['orderId' => 92]], $orders);
        Http::assertSentCount(2);
        Sleep::assertSleptTimes(1);
    }

    public function test_connection_failure_is_retried_and_then_returns_orders(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/orders*' => Http::sequence()
                ->pushFailedConnection()
                ->push(['orders' => [['orderId' => 93]], 'pages' => 1]),
        ]);
        Sleep::fake();

        $orders = $this->client()->findByOrderNumber('1001');

        $this->assertSame([['orderId' => 93]], $orders);
        Http::assertSentCount(2);
        Sleep::assertSleptTimes(1);
    }

    public function test_transient_failures_stop_after_three_retries(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/orders*' => Http::sequence()
                ->push(['message' => 'Unavailable'], 503)
                ->push(['message' => 'Unavailable'], 503)
                ->push(['message' => 'Unavailable'], 503)
                ->push(['message' => 'Unavailable'], 503),
        ]);
        Sleep::fake();

        try {
            $this->client()->findByOrderNumber('1001');
            $this->fail('Expected the ShipStation request to fail.');
        } catch (IntegrationException $exception) {
            $this->assertSame(503, $exception->status);
        }

        Http::assertSentCount(4);
        Sleep::assertSleptTimes(3);
    }

    public function test_non_json_payload_throws_an_explicit_exception(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/orders*' => Http::response('not-json'),
        ]);

        $this->expectException(UnexpectedResponse::class);
        $this->expectExceptionMessage('ShipStation returned an invalid JSON payload.');

        $this->client()->findByOrderNumber('1001');
    }

    public function test_invalid_orders_collection_throws_an_explicit_exception(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/orders*' => Http::response([
                'orders' => 'invalid',
            ]),
        ]);

        $this->expectException(UnexpectedResponse::class);
        $this->expectExceptionMessage('ShipStation could not confirm pagination.');

        $this->client()->findByOrderNumber('1001');
    }

    public function test_invalid_shipments_collection_throws_an_explicit_exception(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/shipments*' => Http::response([
                'shipments' => false,
            ]),
        ]);

        $this->expectException(UnexpectedResponse::class);
        $this->expectExceptionMessage('ShipStation could not confirm pagination.');

        $this->client()->getOrderShipments('1001');
    }

    public function test_malformed_order_element_throws_instead_of_returning_partial_data(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/orders*' => Http::response([
                'orders' => [
                    ['orderId' => 1],
                    'invalid',
                ],
                'pages' => 1,
            ]),
        ]);

        $this->expectException(UnexpectedResponse::class);
        $this->expectExceptionMessage('ShipStation returned an invalid orders collection.');

        $this->client()->findByOrderNumber('1001');
    }

    public function test_missing_orders_collection_throws(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/orders*' => Http::response([]),
        ]);

        $this->expectException(UnexpectedResponse::class);
        $this->client()->findByOrderNumber('1001');
    }

    public function test_empty_shipments_collection_returns_an_empty_result(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://ssapi.shipstation.com/shipments*' => Http::response([
                'shipments' => [],
                'pages' => 0,
            ]),
        ]);

        $shipments = $this->client()->getOrderShipments('1001');

        $this->assertSame([], $shipments);
        Http::assertSentCount(1);
    }

    public function test_build_order_payload_maps_shopify_fields_to_the_shipstation_shape(): void
    {
        $payload = $this->client()->buildOrderPayload([
            'admin_graphql_api_id' => 'gid://shopify/Order/123',
            'order_number' => '65075',
            'created_at' => '2026-06-01T10:00:00Z',
            'email' => 'jane@example.com',
            'total_price' => '49.95',
            'total_tax' => '3.20',
            'billing_address' => ['first_name' => 'Jane', 'last_name' => 'Doe', 'address1' => '1 Main St', 'city' => 'Boston', 'province_code' => 'MA', 'zip' => '02101', 'country_code' => 'US', 'phone' => '555-1000'],
            'shipping_address' => ['first_name' => 'Jane', 'last_name' => 'Doe', 'address1' => '2 Side St', 'city' => 'Boston', 'province_code' => 'MA', 'zip' => '02101', 'country_code' => 'US'],
            'line_items' => [['id' => 111, 'title' => 'Widget', 'sku' => 'WID-1', 'quantity' => 2, 'price' => '10.00']],
            'shipping_lines' => [['price' => '5.00'], ['price' => '2.00']],
        ]);

        $this->assertSame('gid://shopify/Order/123', $payload['orderKey']);
        $this->assertSame('65075', $payload['orderNumber']);
        $this->assertSame('awaiting_shipment', $payload['orderStatus']);
        $this->assertSame('jane@example.com', $payload['customerEmail']);
        $this->assertSame(49.95, $payload['amountPaid']);
        $this->assertSame(3.20, $payload['taxAmount']);
        $this->assertSame(7.0, $payload['shippingAmount']);
        $this->assertSame('Jane Doe', $payload['shipTo']['name']);
        $this->assertSame('2 Side St', $payload['shipTo']['street1']);
        $this->assertSame('MA', $payload['shipTo']['state']);
        $this->assertSame([['lineItemKey' => '111', 'name' => 'Widget', 'sku' => 'WID-1', 'quantity' => 2, 'unitPrice' => 10.0]], $payload['items']);
    }

    public function test_build_order_payload_falls_back_to_billing_address_when_shipping_address_is_missing(): void
    {
        $payload = $this->client()->buildOrderPayload([
            'order_number' => '65075',
            'billing_address' => ['first_name' => 'Jane', 'last_name' => 'Doe', 'city' => 'Boston'],
        ]);

        $this->assertSame('Jane Doe', $payload['shipTo']['name']);
        $this->assertSame('Boston', $payload['shipTo']['city']);
    }

    public function test_build_order_payload_defaults_missing_fields_to_zero_and_empty(): void
    {
        $payload = $this->client()->buildOrderPayload(['name' => '#65075']);

        $this->assertSame('65075', ltrim($payload['orderNumber'], '#'));
        $this->assertSame(0.0, $payload['amountPaid']);
        $this->assertSame(0.0, $payload['taxAmount']);
        $this->assertSame(0.0, $payload['shippingAmount']);
        $this->assertSame([], $payload['items']);
    }

    public function test_create_order_posts_the_built_payload_to_createorder(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/orders/createorder' => Http::response(['orderId' => 555, 'orderNumber' => '65075'])]);

        $created = $this->client()->createOrder(['order_number' => '65075', 'total_price' => '10.00']);

        $this->assertSame(555, $created['orderId']);
        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && parse_url($request->url(), PHP_URL_PATH) === '/orders/createorder'
                && $request['orderKey'] === '65075'
                && $request['orderNumber'] === '65075'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('api-key:api-secret'));
        });
    }

    public function test_create_order_does_not_retry_on_a_transient_failure(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com/orders/createorder' => Http::response('unavailable', 503)]);

        try {
            $this->client()->createOrder(['order_number' => '65075']);
            $this->fail('Expected a IntegrationException.');
        } catch (IntegrationException) {
            // expected
        }

        Http::assertSentCount(1);
    }

    /** @param list<mixed> $arguments */
    #[DataProvider('writeOperations')]
    public function test_shipstation_write_is_not_retried_after_a_server_error(string $path, string $method, array $arguments): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://ssapi.shipstation.com'.$path => Http::response('unavailable', 503)]);

        try {
            $this->client()->{$method}(...$arguments);
            $this->fail('The failed write must be reported.');
        } catch (IntegrationException) {
            Http::assertSentCount(1);
        }
    }

    /** @return array<string, array{string, string, list<mixed>}> */
    public static function writeOperations(): array
    {
        return [
            'update order' => ['/orders/createorder', 'updateOrder', [['orderId' => 1]]],
            'hold' => ['/orders/holduntil', 'holdOrder', [1, '2026-12-10']],
            'release' => ['/orders/restorefromhold', 'restoreOrder', [1]],
            'tag' => ['/orders/addtag', 'addOrderTag', [1, 2]],
            'refresh' => ['/stores/refreshstore*', 'refreshStore', [1]],
            'subscribe' => ['/webhooks/subscribe', 'subscribeWebhook', ['https://example.test/hook', 'SHIP_NOTIFY', 1]],
            'unsubscribe' => ['/webhooks/1', 'unsubscribeWebhook', [1]],
        ];
    }

    private function client(): ShipStationClient
    {
        return new ShipStationClient('api-key', 'api-secret');
    }
}
