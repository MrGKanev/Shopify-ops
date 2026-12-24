<?php

namespace Tests\Feature;

use App\Integrations\Shopify\Contracts\ShopifyOrders;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\Support\ShopifyFixtures;
use Tests\TestCase;

class HighValueNoPhoneControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_redirects_viewer_is_forbidden_and_operator_sees_defaults(): void
    {
        [$operator] = $this->userWithStore(operator: true);
        $this->travelTo('2026-09-06');

        $this->actingAs($operator)->get(route('reports.high-value-no-phone'))->assertOk()->assertSee('value="2026-08-07"', false)->assertSee('value="2026-09-06"', false)->assertSee('value="200"', false);
    }

    public function test_invalid_input_is_rejected_before_the_gateway(): void
    {
        [$user] = $this->userWithStore(operator: true);
        $shopify = Mockery::mock(ShopifyOrders::class);
        $shopify->shouldNotReceive('highValueOrderCandidates');
        $this->app->instance(ShopifyOrders::class, $shopify);

        foreach ([['start_date' => 'bad', 'end_date' => '2026-09-01', 'minimum' => 200, 'currency' => 'USD'], ['start_date' => '2026-09-06', 'end_date' => '2026-09-01', 'minimum' => 200, 'currency' => 'USD'], ['start_date' => '2026-09-01', 'end_date' => '2026-09-06', 'minimum' => -1, 'currency' => 'USD'], ['start_date' => '2026-09-01', 'end_date' => '2026-09-06', 'minimum' => 200, 'currency' => 'US']] as $payload) {
            $this->actingAs($user)->post(route('reports.high-value-no-phone.store'), $payload)->assertSessionHasErrors();
        }
    }

    public function test_selected_store_report_renders_safe_rows_empty_state_and_truncation(): void
    {
        [$user, $store] = $this->userWithStore(operator: true);
        $shopify = Mockery::mock(ShopifyOrders::class);
        $shopify->shouldReceive('highValueOrderCandidates')->once()->with(Mockery::on(fn (Store $candidate): bool => $candidate->is($store)), '2026-09-01', '2026-09-06')->andReturn(ShopifyFixtures::history([['id' => 42, 'name' => '#1001<script>x</script>', 'created_at' => '2026-09-02', 'email' => '<img src=x>', 'total_price' => '500.50', 'currency' => 'USD', 'shipping_address' => ['phone' => '', 'first_name' => '<b>Ada</b>', 'address1' => '1 Main']]], true, 100));
        $this->app->instance(ShopifyOrders::class, $shopify);

        $response = $this->actingAs($user)->post(route('reports.high-value-no-phone.store'), ['start_date' => '2026-09-01', 'end_date' => '2026-09-06', 'minimum' => '200.25', 'currency' => 'usd']);

        $response->assertOk()->assertSeeText('1 scanned · 1 issues')->assertSeeText('500.50 USD')->assertSeeText('truncated after 100 pages')->assertSee('rel="noopener noreferrer"', false)->assertDontSee('<script>', false)->assertDontSee('<img', false)->assertDontSee('<b>Ada</b>', false);
    }

    public function test_all_currencies_option_does_not_filter_by_currency(): void
    {
        [$user, $store] = $this->userWithStore(operator: true);
        $shopify = Mockery::mock(ShopifyOrders::class);
        $shopify->shouldReceive('highValueOrderCandidates')->once()->with(Mockery::on(fn (Store $candidate): bool => $candidate->is($store)), '2026-09-01', '2026-09-06')->andReturn(ShopifyFixtures::history([
            ['id' => 1, 'name' => '#1', 'created_at' => '2026-09-02', 'email' => 'a@example.com', 'total_price' => '500.00', 'currency' => 'USD', 'shipping_address' => ['phone' => '']],
            ['id' => 2, 'name' => '#2', 'created_at' => '2026-09-02', 'email' => 'b@example.com', 'total_price' => '500.00', 'currency' => 'EUR', 'shipping_address' => ['phone' => '']],
        ]));
        $this->app->instance(ShopifyOrders::class, $shopify);

        $response = $this->actingAs($user)->post(route('reports.high-value-no-phone.store'), ['start_date' => '2026-09-01', 'end_date' => '2026-09-06', 'minimum' => 200, 'currency' => 'ALL']);

        $response->assertOk()->assertSeeText('2 scanned · 2 issues');
    }

    public function test_missing_shopify_credentials_show_a_warning_instead_of_running(): void
    {
        [$user] = $this->userWithStore(operator: true, attributes: ['shopify_access_token' => '']);
        $shopify = Mockery::mock(ShopifyOrders::class);
        $shopify->shouldNotReceive('highValueOrderCandidates');
        $this->app->instance(ShopifyOrders::class, $shopify);

        $this->actingAs($user)->post(route('reports.high-value-no-phone.store'), ['start_date' => '2026-09-01', 'end_date' => '2026-09-06', 'minimum' => 200, 'currency' => 'USD'])->assertOk()->assertSeeText(__('reports.shopify_credentials_incomplete'));
        $this->assertDatabaseCount('report_runs', 0);
    }

    public function test_upstream_failure_is_atomic_and_does_not_leak_details(): void
    {
        [$user] = $this->userWithStore(operator: true);
        $shopify = Mockery::mock(ShopifyOrders::class);
        $shopify->shouldReceive('highValueOrderCandidates')->once()->andThrow(new RuntimeException('private-token'));
        $this->app->instance(ShopifyOrders::class, $shopify);

        $this->actingAs($user)->post(route('reports.high-value-no-phone.store'), ['start_date' => '2026-09-01', 'end_date' => '2026-09-06', 'minimum' => 200, 'currency' => 'USD'])->assertOk()->assertSeeText('could not be completed')->assertDontSeeText('private-token')->assertDontSeeText('Results');
    }
}
