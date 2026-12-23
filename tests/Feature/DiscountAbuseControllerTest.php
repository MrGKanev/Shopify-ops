<?php

namespace Tests\Feature;

use App\Integrations\Shopify\Contracts\ShopifyOrders;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\Support\ShopifyFixtures;
use Tests\TestCase;

class DiscountAbuseControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_defaults_validation_and_configuration_guard(): void
    {
        [$operator] = $this->userWithStore(true, ['shopify_access_token' => '']);
        $this->actingAs($operator)->get('/reports/discount-abuse')->assertOk()->assertSee('value="3"', false);
        $this->actingAs($operator)->post('/reports/discount-abuse', ['start_date' => '2026-09-01', 'end_date' => '2026-09-07', 'minimum_emails' => 1])->assertSessionHasErrors('minimum_emails');
        $this->actingAs($operator)->post('/reports/discount-abuse', ['start_date' => '2026-09-01', 'end_date' => '2026-09-07', 'minimum_emails' => 2])->assertOk()->assertSeeText('credentials are incomplete');
    }

    public function test_success_truncation_xss_and_safe_failure(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $address = ['address1' => '1 Main St', 'city' => 'Austin', 'zip' => '78701', 'country_code' => 'US'];
        $shopify = Mockery::mock(ShopifyOrders::class);
        $shopify->shouldReceive('discountAbuseCandidates')->once()->with(Mockery::on(fn (Store $candidate): bool => $candidate->is($store)), '2026-09-01', '2026-09-07')->andReturn(ShopifyFixtures::history([['id' => '42', 'name' => '#<script>', 'email' => 'a@x.com', 'total_price' => 10, 'currency' => 'USD', 'discount_codes' => [['code' => 'SAVE']], 'shipping_address' => $address], ['id' => '43', 'name' => '#2', 'email' => '<img>@x.com', 'total_price' => 20, 'currency' => 'EUR', 'discount_codes' => [['code' => 'SAVE']], 'shipping_address' => $address]], true, 100));
        $this->app->instance(ShopifyOrders::class, $shopify);
        $this->actingAs($operator)->post('/reports/discount-abuse', ['start_date' => '2026-09-01', 'end_date' => '2026-09-07', 'minimum_emails' => 2])->assertOk()->assertSeeText('2 scanned · 1 suspicious clusters')->assertSeeText('truncated after 100 pages')->assertSeeTextInOrder(['20.00 EUR', '10.00 USD'])->assertDontSee('<script>', false)->assertDontSee('<img>', false);

        $shopify = Mockery::mock(ShopifyOrders::class);
        $shopify->shouldReceive('discountAbuseCandidates')->andThrow(new RuntimeException('secret'));
        $this->app->instance(ShopifyOrders::class, $shopify);
        $this->actingAs($operator)->post('/reports/discount-abuse', ['start_date' => '2026-09-01', 'end_date' => '2026-09-07', 'minimum_emails' => 2])->assertOk()->assertSeeText('could not be completed')->assertDontSeeText('secret');
    }
}
