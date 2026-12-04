<?php

namespace Tests\Feature\Integrations\ShipStation;

use App\Integrations\Exceptions\UnexpectedResponse;
use App\Integrations\ShipStation\ShipStationClient;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShipStationBacklogAndWebhookTest extends TestCase
{
    private function client(): ShipStationClient
    {
        return new ShipStationClient('api-key', 'api-secret');
    }

    private static function order(int $id, int $storeId = 42, string $status = 'awaiting_shipment'): array
    {
        return ['orderId' => $id, 'orderStatus' => $status, 'advancedOptions' => ['storeId' => $storeId]];
    }

    private static function page(array $orders, int $page = 1, int $pages = 1, ?int $total = null): array
    {
        return ['orders' => $orders, 'page' => $page, 'pages' => $pages, 'total' => $total ?? count($orders)];
    }

    public function test_backlog_reads_every_page_of_both_open_statuses(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(self::page([self::order(1)], 1, 2, 2))
            ->push(self::page([self::order(2)], 2, 2, 2))
            ->push(self::page([self::order(3, status: 'on_hold')]))]);

        $this->assertSame([1, 2, 3], array_column($this->client()->fetchBacklogOrders(42), 'orderId'));
    }

    /** @return array<string, array{list<array<string, mixed>>}> */
    public static function untrustworthyBacklogs(): array
    {
        return [
            'no pagination data' => [[['orders' => []]]],
            'another store' => [[self::page([self::order(1, 7)])]],
            'another status' => [[self::page([self::order(1, status: 'shipped')])]],
            'fewer orders than the total' => [[self::page([self::order(1)], total: 2)]],
            'more than the page limit' => [[self::page([self::order(1)], pages: 21)]],
            'total changes between pages' => [[self::page([self::order(1)], 1, 2, 2), self::page([self::order(2)], 2, 2, 3)]],
            'empty later page' => [[self::page([self::order(1)], 1, 2, 2), self::page([], 2, 2, 2)]],
            'wrong page number' => [[self::page([self::order(1)], page: 2)]],
        ];
    }

    /** @param list<array<string, mixed>> $responses */
    #[DataProvider('untrustworthyBacklogs')]
    public function test_backlog_fails_instead_of_returning_a_partial_list(array $responses): void
    {
        $sequence = Http::sequence();
        foreach ($responses as $response) {
            $sequence->push($response);
        }
        Http::fake(['*' => $sequence]);

        $this->expectException(UnexpectedResponse::class);

        $this->client()->fetchBacklogOrders(42);
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function brokenOrderResponses(): array
    {
        $cases = [];
        foreach (['fetchAllOrders', 'fetchAwaitingOrders', 'fetchActiveOrders'] as $method) {
            foreach (['empty body' => [], 'no orders' => ['pages' => 1], 'no page count' => ['orders' => []], 'orders without pages' => ['orders' => [['orderId' => 1]], 'pages' => 0]] as $case => $body) {
                $cases[$method.': '.$case] = [$method, $body];
            }
        }

        return $cases;
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('brokenOrderResponses')]
    public function test_a_broken_order_response_is_not_read_as_no_orders(string $method, array $body): void
    {
        Http::fake(['*' => Http::response($body)]);

        $this->expectException(UnexpectedResponse::class);

        $this->client()->{$method}(...($method === 'fetchAllOrders' ? ['2026-10-01', '2026-10-02'] : []));
    }

    public function test_removing_an_already_removed_webhook_succeeds(): void
    {
        Http::fake(['https://ssapi.shipstation.com/webhooks/5' => Http::response([], 404)]);

        $this->client()->unsubscribeWebhook(5);

        Http::assertSentCount(1);
    }

    public function test_unconfirmed_webhook_removal_is_an_error(): void
    {
        Http::fake(['*' => Http::response(['success' => false])]);

        $this->expectException(UnexpectedResponse::class);

        $this->client()->unsubscribeWebhook(5);
    }

    public function test_a_subscription_without_an_id_is_an_error(): void
    {
        Http::fake(['*' => Http::response([])]);

        $this->expectException(UnexpectedResponse::class);

        $this->client()->subscribeWebhook('https://ops.example.com/hook', 'SHIP_NOTIFY', 42);
    }
}
