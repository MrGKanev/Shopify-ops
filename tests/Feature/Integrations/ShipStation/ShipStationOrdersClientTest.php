<?php

namespace Tests\Feature\Integrations\ShipStation;

use App\Domain\Orders\PhoneNumberValidator;
use App\Integrations\Exceptions\IntegrationException;
use App\Integrations\Exceptions\UnexpectedResponse;
use App\Integrations\ShipStation\ShipStationOrderPayload;
use App\Integrations\ShipStation\ShipStationOrdersClient;
use App\Integrations\ShipStation\ShipStationTransport;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShipStationOrdersClientTest extends TestCase
{
    public function test_hold_sends_the_order_and_hold_date_and_accepts_a_confirmed_result(): void
    {
        Http::fake(['https://ssapi.shipstation.com/orders/holduntil' => Http::response(['success' => true, 'message' => 'Order held'])]);

        $this->client()->holdOrder(77, '2026-11-02');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->data() === ['orderId' => 77, 'holdUntilDate' => '2026-11-02']);
        Http::assertSentCount(1);
    }

    public function test_restore_and_tag_send_only_the_order_action_fields(): void
    {
        Http::fake([
            'https://ssapi.shipstation.com/orders/restorefromhold' => Http::response(['success' => true]),
            'https://ssapi.shipstation.com/orders/addtag' => Http::response(['success' => true]),
        ]);

        $this->client()->restoreOrder(77);
        $this->client()->addOrderTag(77, 12);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/orders/restorefromhold') && $request->data() === ['orderId' => 77]);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/orders/addtag') && $request->data() === ['orderId' => 77, 'tagId' => 12]);
    }

    /** @return array<string, array{string, string, list<mixed>, array<string, mixed>}> */
    public static function unconfirmedActions(): array
    {
        $cases = [];
        foreach (['hold' => ['/orders/holduntil', 'holdOrder', [77, '2026-11-02']], 'restore' => ['/orders/restorefromhold', 'restoreOrder', [77]], 'tag' => ['/orders/addtag', 'addOrderTag', [77, 12]]] as $action => [$path, $method, $arguments]) {
            $cases[$action.' reported as failed'] = [$path, $method, $arguments, ['success' => false, 'message' => 'Order not found']];
            $cases[$action.' without a success flag'] = [$path, $method, $arguments, ['message' => 'ok']];
            $cases[$action.' with a truthy string flag'] = [$path, $method, $arguments, ['success' => 'true']];
        }

        return $cases;
    }

    /**
     * @param  list<mixed>  $arguments
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('unconfirmedActions')]
    public function test_an_order_action_shipstation_does_not_confirm_is_reported_as_failed(string $path, string $method, array $arguments, array $body): void
    {
        Http::fake(['https://ssapi.shipstation.com'.$path => Http::response($body)]);

        try {
            $this->client()->{$method}(...$arguments);
            $this->fail('An unconfirmed order action must not look successful.');
        } catch (UnexpectedResponse $exception) {
            $this->assertSame('ShipStation did not confirm the order action.', $exception->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_get_order_reads_the_order_by_its_shipstation_id(): void
    {
        Http::fake(['https://ssapi.shipstation.com/orders/77' => Http::response(['orderId' => 77, 'orderNumber' => '1001'])]);

        $this->assertSame(['orderId' => 77, 'orderNumber' => '1001'], $this->client()->getOrder(77));
    }

    public function test_get_order_reports_a_missing_order_without_retrying(): void
    {
        Http::fake(['https://ssapi.shipstation.com/orders/77' => Http::response(['message' => 'Not found'], 404)]);

        try {
            $this->client()->getOrder(77);
            $this->fail('A missing order must be reported.');
        } catch (IntegrationException $exception) {
            $this->assertSame(404, $exception->status);
        }
        Http::assertSentCount(1);
    }

    public function test_update_order_posts_the_given_payload_unchanged(): void
    {
        Http::fake(['https://ssapi.shipstation.com/orders/createorder' => Http::response(['orderId' => 77, 'orderKey' => 'abc'])]);
        $payload = ['orderId' => 77, 'orderKey' => 'abc', 'orderStatus' => 'awaiting_shipment', 'shipTo' => ['name' => 'Ana']];

        $this->assertSame(['orderId' => 77, 'orderKey' => 'abc'], $this->client()->updateOrder($payload));

        Http::assertSent(fn (Request $request): bool => $request->data() === $payload);
    }

    public function test_order_number_lookup_is_limited_to_the_given_shipstation_store(): void
    {
        Http::fake(['https://ssapi.shipstation.com/orders*' => Http::response(['orders' => [['orderId' => 1]], 'pages' => 1])]);

        $this->client()->findByOrderNumber('1001', 42);
        $this->client()->findByOrderNumber('1002');

        $queries = [];
        Http::assertSent(function (Request $request) use (&$queries): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $queries[] = $query;

            return true;
        });
        $this->assertSame('42', $queries[0]['storeId']);
        $this->assertSame('1001', $queries[0]['orderNumber']);
        $this->assertArrayNotHasKey('storeId', $queries[1]);
    }

    private function client(): ShipStationOrdersClient
    {
        return new ShipStationOrdersClient(new ShipStationTransport('api-key', 'api-secret'), new ShipStationOrderPayload(new PhoneNumberValidator));
    }
}
