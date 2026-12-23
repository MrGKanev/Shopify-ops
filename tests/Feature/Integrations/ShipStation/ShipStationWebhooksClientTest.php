<?php

namespace Tests\Feature\Integrations\ShipStation;

use App\Integrations\Exceptions\IntegrationException;
use App\Integrations\Exceptions\UnexpectedResponse;
use App\Integrations\ShipStation\ShipStationTransport;
use App\Integrations\ShipStation\ShipStationWebhooksClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShipStationWebhooksClientTest extends TestCase
{
    public function test_subscriptions_are_returned_as_listed_by_shipstation(): void
    {
        $hooks = [['WebHookID' => 1, 'HookType' => 'SHIP_NOTIFY'], ['WebHookID' => 2, 'HookType' => 'ORDER_NOTIFY']];
        Http::fake(['https://ssapi.shipstation.com/webhooks' => Http::response(['webhooks' => $hooks])]);

        $this->assertSame($hooks, $this->client()->webhookSubscriptions());
    }

    public function test_no_subscriptions_is_an_empty_list(): void
    {
        Http::fake(['https://ssapi.shipstation.com/webhooks' => Http::response(['webhooks' => []])]);

        $this->assertSame([], $this->client()->webhookSubscriptions());
    }

    public function test_a_malformed_subscription_list_is_rejected(): void
    {
        Http::fake(['https://ssapi.shipstation.com/webhooks' => Http::response(['webhooks' => ['not-a-hook']])]);

        $this->expectException(UnexpectedResponse::class);

        $this->client()->webhookSubscriptions();
    }

    public function test_subscribe_sends_the_target_topic_and_store_and_returns_the_new_id(): void
    {
        Http::fake(['https://ssapi.shipstation.com/webhooks/subscribe' => Http::response(['WebHookID' => '314'])]);

        $this->assertSame(314, $this->client()->subscribeWebhook('https://ops.example.com/webhooks/shipstation/7', 'SHIP_NOTIFY', 42));

        Http::assertSent(fn (Request $request): bool => $request->data() === [
            'target_url' => 'https://ops.example.com/webhooks/shipstation/7',
            'event' => 'SHIP_NOTIFY',
            'store_id' => 42,
            'friendly_name' => 'Shopify Ops SHIP_NOTIFY',
        ]);
    }

    /** @return array<string, array{mixed}> */
    public static function invalidSubscriptionIds(): array
    {
        return ['zero' => [0], 'negative' => [-5], 'text' => ['abc'], 'fraction' => [1.5], 'null' => [null]];
    }

    #[DataProvider('invalidSubscriptionIds')]
    public function test_a_subscription_without_a_positive_id_is_not_confirmed(mixed $id): void
    {
        Http::fake(['https://ssapi.shipstation.com/webhooks/subscribe' => Http::response(['WebHookID' => $id])]);

        $this->expectException(UnexpectedResponse::class);
        $this->expectExceptionMessage('ShipStation did not confirm the webhook subscription.');

        $this->client()->subscribeWebhook('https://ops.example.com/hook', 'ORDER_NOTIFY', 42);
    }

    public function test_unsubscribe_accepts_a_confirmed_removal(): void
    {
        Http::fake(['https://ssapi.shipstation.com/webhooks/5' => Http::response(['success' => true])]);

        $this->client()->unsubscribeWebhook(5);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE');
    }

    public function test_unsubscribe_reports_a_server_error_instead_of_treating_it_as_removed(): void
    {
        Http::fake(['https://ssapi.shipstation.com/webhooks/5' => Http::response(['message' => 'error'], 500)]);

        $this->expectException(IntegrationException::class);

        $this->client()->unsubscribeWebhook(5);
    }

    public function test_recent_monitoring_shipments_are_read_for_one_store_with_items(): void
    {
        Http::fake(['https://ssapi.shipstation.com/shipments*' => Http::response(['shipments' => [['shipmentId' => 1]], 'pages' => 1])]);

        $this->assertSame([['shipmentId' => 1]], $this->client()->recentMonitoringShipments(42, '2026-10-28 00:00:00'));

        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['storeId'] === '42' && $query['createDateStart'] === '2026-10-28 00:00:00' && $query['includeShipmentItems'] === 'true';
        });
    }

    public function test_recent_monitoring_shipments_refuse_a_scan_above_twenty_pages(): void
    {
        Http::fake(['https://ssapi.shipstation.com/shipments*' => Http::response(['shipments' => [['shipmentId' => 1]], 'pages' => 21])]);

        $this->expectException(UnexpectedResponse::class);
        $this->expectExceptionMessage('ShipStation monitoring pagination exceeds the safe scan limit.');

        $this->client()->recentMonitoringShipments(42, '2026-10-28 00:00:00');
    }

    public function test_recent_monitoring_shipments_do_not_read_missing_pagination_as_no_shipments(): void
    {
        Http::fake(['https://ssapi.shipstation.com/shipments*' => Http::response(['shipments' => []])]);

        $this->expectException(UnexpectedResponse::class);

        $this->client()->recentMonitoringShipments(42, '2026-10-28 00:00:00');
    }

    private function client(): ShipStationWebhooksClient
    {
        return new ShipStationWebhooksClient(new ShipStationTransport('api-key', 'api-secret'));
    }
}
