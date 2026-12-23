<?php

namespace Tests\Feature\Integrations\ShipStation;

use App\Integrations\Exceptions\IntegrationException;
use App\Integrations\Exceptions\UnexpectedResponse;
use App\Integrations\ShipStation\ShipStationTransport;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShipStationTransportTest extends TestCase
{
    /** @return array<string, array{string, string, string, string}> */
    public static function shopDays(): array
    {
        return [
            'UTC shop' => ['UTC', '2026-10-28', '2026-10-27 17:00:00', '2026-10-28 16:59:59'],
            'Sofia shop on the European DST change' => ['Europe/Sofia', '2026-10-25', '2026-10-24 14:00:00', '2026-10-25 14:59:59'],
            'Pacific shop on the US DST change' => ['America/Los_Angeles', '2026-11-01', '2026-11-01 00:00:00', '2026-11-01 23:59:59'],
            'New York shop across the year end' => ['America/New_York', '2026-12-31', '2026-12-30 21:00:00', '2026-12-31 20:59:59'],
        ];
    }

    #[DataProvider('shopDays')]
    public function test_a_shop_calendar_day_is_sent_as_its_pacific_time_bounds(string $timezone, string $date, string $start, string $end): void
    {
        $transport = new ShipStationTransport('api-key', 'api-secret', $timezone);

        $this->assertSame($start, $transport->dayStart($date));
        $this->assertSame($end, $transport->dayEnd($date));
    }

    public function test_a_redirect_is_rejected_instead_of_followed(): void
    {
        Http::fake(['https://ssapi.shipstation.com/orders*' => Http::response('', 302, ['Location' => 'https://attacker.example/orders'])]);

        $this->expectException(UnexpectedResponse::class);
        $this->expectExceptionMessage('The integration returned an unexpected redirect.');

        $this->transport()->get('/orders', []);
    }

    public function test_a_spent_rate_limit_after_a_write_pauses_before_the_next_request(): void
    {
        Http::fake(['https://ssapi.shipstation.com/orders/createorder' => Http::response(['orderId' => 1], 200, ['X-Rate-Limit-Remaining' => '0', 'X-Rate-Limit-Reset' => '4'])]);

        $this->assertSame(['orderId' => 1], $this->transport()->post('/orders/createorder', ['orderKey' => 'A']));

        Sleep::assertSequence([Sleep::for(4)->seconds()]);
    }

    public function test_a_remaining_rate_limit_does_not_pause(): void
    {
        Http::fake(['https://ssapi.shipstation.com/orders*' => Http::response(['orders' => []], 200, ['X-Rate-Limit-Remaining' => '1', 'X-Rate-Limit-Reset' => '40'])]);

        $this->transport()->get('/orders', []);

        Sleep::assertNeverSlept();
    }

    public function test_a_write_rejected_with_429_is_reported_and_not_repeated(): void
    {
        Http::fake(['https://ssapi.shipstation.com/orders/createorder' => Http::response(['message' => 'Too Many Requests'], 429)]);

        try {
            $this->transport()->post('/orders/createorder', ['orderKey' => 'A']);
            $this->fail('A rejected write must be reported.');
        } catch (IntegrationException $exception) {
            $this->assertSame(429, $exception->status);
        }
        Http::assertSentCount(1);
    }

    public function test_requests_carry_basic_auth_and_tag_the_log_context_with_the_store(): void
    {
        Http::fake(['https://ssapi.shipstation.com/orders*' => Http::response(['orders' => []])]);

        (new ShipStationTransport('api-key', 'api-secret', 'UTC', 31))->get('/orders', ['pageSize' => 1]);

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Basic '.base64_encode('api-key:api-secret')));
        $this->assertSame(31, Context::get('store_id'));
    }

    public function test_unconfirmed_pagination_reads_a_single_page_when_shipstation_omits_the_page_count(): void
    {
        Http::fake(['https://ssapi.shipstation.com/shipments*' => Http::response(['shipments' => [['shipmentId' => 1]]])]);

        $this->assertSame([['shipmentId' => 1]], $this->transport()->paginate('/shipments', [], 'shipments'));
        Http::assertSentCount(1);
    }

    public function test_pagination_refuses_a_page_count_above_the_requested_maximum(): void
    {
        Http::fake(['https://ssapi.shipstation.com/shipments*' => Http::response(['shipments' => [['shipmentId' => 1]], 'pages' => 4])]);

        $this->expectException(UnexpectedResponse::class);

        $this->transport()->paginate('/shipments', [], 'shipments', confirmPages: true, maximumPages: 3);
    }

    public function test_pagination_at_exactly_the_maximum_reads_every_page(): void
    {
        Http::fake(['https://ssapi.shipstation.com/shipments*' => fn (Request $request) => Http::response(['shipments' => [['shipmentId' => (int) $request['page']]], 'pages' => 3])]);

        $this->assertSame([1, 2, 3], array_column($this->transport()->paginate('/shipments', [], 'shipments', confirmPages: true, maximumPages: 3), 'shipmentId'));
    }

    public function test_confirmed_pagination_rejects_items_with_zero_pages(): void
    {
        Http::fake(['https://ssapi.shipstation.com/shipments*' => Http::response(['shipments' => [['shipmentId' => 1]], 'pages' => 0])]);

        $this->expectException(UnexpectedResponse::class);
        $this->expectExceptionMessage('ShipStation could not confirm pagination.');

        $this->transport()->paginate('/shipments', [], 'shipments', confirmPages: true);
    }

    private function transport(): ShipStationTransport
    {
        return new ShipStationTransport('api-key', 'api-secret');
    }
}
