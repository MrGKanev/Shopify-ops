<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\ShipStationFixtures;
use Tests\TestCase;

class PackageDimensionsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const COMPLETE = ['units' => 'inches', 'length' => 7, 'width' => 5, 'height' => 6];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function operator(): User
    {
        $operator = User::factory()->operator()->create();
        $operator->stores()->attach(Store::factory()->create(['store_number' => (string) ShipStationFixtures::STORE_NUMBER]));

        return $operator;
    }

    /** @param list<array<string, mixed>> $orders */
    private function page(array $orders, int $pages = 1, ?int $total = null): array
    {
        return ['orders' => $orders, 'page' => 1, 'pages' => $pages, 'total' => $total ?? count($orders)];
    }

    private function order(string $number, string $status, mixed $dimensions): array
    {
        return ShipStationFixtures::order($number, ['orderStatus' => $status, 'dimensions' => $dimensions]);
    }

    public function test_lists_open_orders_of_the_store_with_the_missing_dimension_and_only_reads(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push($this->page([$this->order('1001', 'awaiting_shipment', self::COMPLETE), $this->order('1002', 'awaiting_shipment', ['length' => 7, 'width' => 0, 'height' => 6])]))
            ->push($this->page([$this->order('1003', 'on_hold', null)]))]);

        $response = $this->actingAs($this->operator())->get(route('print-queue.dimensions', ['generate' => 1]))->assertOk();

        $this->assertSame(['1002' => ['width' => 'zero'], '1003' => ['length' => 'missing', 'width' => 'missing', 'height' => 'missing']], array_column($response->viewData('result')['rows'], 'problems', 'number'));
        $this->assertSame(3, $response->viewData('result')['checked']);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && (int) $request['storeId'] === ShipStationFixtures::STORE_NUMBER);
    }

    public function test_incomplete_read_never_looks_like_a_clean_result(): void
    {
        Http::fake(['*' => Http::response($this->page([$this->order('1001', 'awaiting_shipment', self::COMPLETE)], total: 5))]);

        $this->actingAs($this->operator())->get(route('print-queue.dimensions', ['generate' => 1]))->assertOk()
            ->assertViewHas('result', null)->assertViewHas('failure', 'lookup')
            ->assertSeeText(__('The open orders could not be read completely, so no list is shown. This does not mean that all orders have dimensions. Try again later.'));
    }

    public function test_page_limit_and_api_errors_are_reported_without_a_list(): void
    {
        $operator = $this->operator();
        Http::fake(['*' => Http::sequence()->push($this->page([$this->order('1', 'awaiting_shipment', null)], pages: 21))->push(['Message' => 'secret'], 401)]);

        foreach (range(1, 2) as $attempt) {
            $this->actingAs($operator)->get(route('print-queue.dimensions', ['generate' => 1]))->assertOk()
                ->assertViewHas('failure', 'lookup')->assertDontSeeText('secret');
        }
    }

    public function test_no_open_orders_says_nothing_was_checked(): void
    {
        Http::fake(['*' => Http::response($this->page([], pages: 0))]);

        $this->actingAs($this->operator())->get(route('print-queue.dimensions', ['generate' => 1]))->assertOk()
            ->assertSeeText(__('ShipStation returned no open orders, so nothing was checked.'))
            ->assertDontSeeText(__('All checked orders have length, width and height above zero.'));
    }

    public function test_opening_the_page_reads_nothing_and_viewers_are_refused(): void
    {
        $this->actingAs($this->operator())->get(route('print-queue.dimensions'))->assertOk();
        $viewer = User::factory()->create();
        $viewer->stores()->attach(Store::factory()->create());
        $this->actingAs($viewer)->get(route('print-queue.dimensions', ['generate' => 1]))->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_unconfigured_shipstation_is_reported(): void
    {
        ShipStationFixtures::bindUnconfigured();

        $this->actingAs($this->operator())->get(route('print-queue.dimensions', ['generate' => 1]))->assertOk()->assertViewHas('failure', 'configuration');
    }
}
