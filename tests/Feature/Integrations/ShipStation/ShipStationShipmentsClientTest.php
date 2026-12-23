<?php

namespace Tests\Feature\Integrations\ShipStation;

use App\Integrations\Exceptions\UnexpectedResponse;
use App\Integrations\ShipStation\ShipStationShipmentsClient;
use App\Integrations\ShipStation\ShipStationTransport;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShipStationShipmentsClientTest extends TestCase
{
    public function test_order_cost_shipments_combine_labels_and_labels_voided_in_the_period(): void
    {
        Http::fake(['https://ssapi.shipstation.com/shipments*' => Http::sequence()
            ->push(['shipments' => [['shipmentId' => 1]], 'pages' => 1])
            ->push(['shipments' => [['shipmentId' => 2, 'voided' => true]], 'pages' => 1])]);

        $shipments = (new ShipStationShipmentsClient(new ShipStationTransport('api-key', 'api-secret', 'Europe/Sofia')))
            ->getOrderCostShipments(77, 12, '2026-10-01', '2026-10-07');

        $this->assertSame([['shipmentId' => 1], ['shipmentId' => 2, 'voided' => true]], $shipments);
        $queries = $this->sentQueries();
        $this->assertSame(['orderId' => '77', 'storeId' => '12', 'pageSize' => '500', 'page' => '1'], $queries[0]);
        $this->assertSame('2026-09-30 14:00:00', $queries[1]['voidDateStart']);
        $this->assertSame('2026-10-07 13:59:59', $queries[1]['voidDateEnd']);
        $this->assertSame('12', $queries[1]['storeId']);
    }

    /** @return array<string, array{int}> */
    public static function invalidStoreNumbers(): array
    {
        return ['zero' => [0], 'negative' => [-3]];
    }

    #[DataProvider('invalidStoreNumbers')]
    public function test_store_scoped_reads_refuse_an_invalid_store_number_without_calling_shipstation(int $storeId): void
    {
        foreach (['fetchShipmentsByDate', 'fetchVoidedShipments'] as $method) {
            try {
                $this->client()->{$method}('2026-10-01', '2026-10-02', $storeId);
                $this->fail('An invalid store number must be refused.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('A positive ShipStation store number is required.', $exception->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_account_wide_shipment_reads_are_not_capped_at_twenty_pages(): void
    {
        Http::fake(['https://ssapi.shipstation.com/shipments*' => fn (Request $request) => Http::response(['shipments' => [['shipmentId' => (int) $request['page']]], 'pages' => 21])]);

        $this->assertCount(21, $this->client()->fetchShipmentsByDate('2026-10-01', '2026-10-02'));
    }

    public function test_rates_are_returned_when_every_rate_is_complete(): void
    {
        $rates = [
            ['serviceCode' => 'ground', 'serviceName' => 'Ground', 'shipmentCost' => 8.5, 'otherCost' => 0],
            ['serviceCode' => 'express', 'shipmentCost' => '19.10', 'otherCost' => '1.20'],
        ];
        Http::fake(['https://ssapi.shipstation.com/shipments/getrates' => Http::response($rates)]);

        $this->assertSame($rates, $this->client()->getRates(['carrierCode' => 'ups']));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request->data() === ['carrierCode' => 'ups']);
    }

    public function test_an_empty_rate_list_is_returned_as_no_rates(): void
    {
        Http::fake(['https://ssapi.shipstation.com/shipments/getrates' => Http::response([])]);

        $this->assertSame([], $this->client()->getRates(['carrierCode' => 'ups']));
    }

    /** @return array<string, array{mixed}> */
    public static function untrustworthyRates(): array
    {
        $rate = ['serviceCode' => 'ground', 'shipmentCost' => 8.5, 'otherCost' => 0];

        return [
            'object instead of list' => [['rates' => [$rate]]],
            'missing service code' => [[['shipmentCost' => 8.5, 'otherCost' => 0]]],
            'blank service code' => [[[...$rate, 'serviceCode' => ' ']]],
            'repeated service' => [[$rate, $rate]],
            'service name not text' => [[[...$rate, 'serviceName' => 5]]],
            'missing other cost' => [[['serviceCode' => 'ground', 'shipmentCost' => 8.5]]],
            'non-numeric cost' => [[[...$rate, 'shipmentCost' => 'free']]],
            'negative cost' => [[[...$rate, 'shipmentCost' => -1]]],
            'negative other cost' => [[[...$rate, 'otherCost' => -0.01]]],
        ];
    }

    #[DataProvider('untrustworthyRates')]
    public function test_rates_are_rejected_when_any_rate_cannot_be_compared(mixed $body): void
    {
        Http::fake(['https://ssapi.shipstation.com/shipments/getrates' => Http::response($body)]);

        $this->expectException(UnexpectedResponse::class);

        $this->client()->getRates(['carrierCode' => 'ups']);
    }

    private function client(): ShipStationShipmentsClient
    {
        return new ShipStationShipmentsClient(new ShipStationTransport('api-key', 'api-secret'));
    }

    /** @return list<array<string, string>> */
    private function sentQueries(): array
    {
        return Http::recorded()->map(function (array $pair): array {
            parse_str((string) parse_url($pair[0]->url(), PHP_URL_QUERY), $query);

            return $query;
        })->values()->all();
    }
}
