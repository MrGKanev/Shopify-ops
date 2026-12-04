<?php

namespace Tests\Feature;

use App\Integrations\Exceptions\IntegrationException;
use App\Integrations\Shopify\Exceptions\ShopifyResponseException;
use App\Integrations\Shopify\ShopifyAccessToken;
use App\Integrations\Shopify\ShopifyGraphqlTransport;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class ShopifyClientCredentialsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string TOKEN_URL = 'https://acme.myshopify.com/admin/oauth/access_token';

    private function store(array $attributes = []): Store
    {
        return Store::factory()->create($attributes + ['shopify_store' => 'acme', 'shopify_access_token' => null, 'shopify_client_id' => 'client', 'shopify_client_secret' => 'secret']);
    }

    public function test_a_token_is_requested_once_and_used_for_api_calls(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'short-lived', 'expires_in' => 86399]),
            '*/graphql.json' => Http::response(['data' => ['shop' => ['name' => 'Acme']]]),
        ]);
        $store = $this->store();
        $transport = app(ShopifyGraphqlTransport::class);

        $transport->graphql($store, 'query { shop { name } }');
        $transport->graphql($store, 'query { shop { name } }');

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::TOKEN_URL && $request->isForm() && $request['grant_type'] === 'client_credentials' && $request['client_id'] === 'client' && $request['client_secret'] === 'secret');
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('X-Shopify-Access-Token', 'short-lived'));
    }

    public function test_the_token_is_renewed_before_it_expires_and_after_credentials_change(): void
    {
        Http::fakeSequence()
            ->push(['access_token' => 'first', 'expires_in' => 86399])
            ->push(['access_token' => 'second', 'expires_in' => 86399])
            ->push(['access_token' => 'third', 'expires_in' => 86399]);
        $store = $this->store();
        $tokens = app(ShopifyAccessToken::class);
        $this->assertSame('first', $tokens->for($store));

        $this->travel(86399 - 299)->seconds();
        $this->assertSame('second', $tokens->for($store));
        $store->shopify_client_secret = 'rotated';
        $this->assertSame('third', $tokens->for($store));
    }

    public function test_a_rejected_token_is_dropped(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::sequence()->push(['access_token' => 'revoked', 'expires_in' => 86399])->push(['access_token' => 'fresh', 'expires_in' => 86399]),
            '*/graphql.json' => Http::response([], 401),
        ]);
        $store = $this->store();

        try {
            app(ShopifyGraphqlTransport::class)->graphql($store, 'query { shop { name } }');
            $this->fail('Expected the rejected request to throw.');
        } catch (IntegrationException $exception) {
            $this->assertStringNotContainsString('secret', $exception->getMessage());
        }

        $this->assertSame('fresh', app(ShopifyAccessToken::class)->for($store));
    }

    public function test_an_unusable_token_response_is_rejected(): void
    {
        Http::fake([self::TOKEN_URL => Http::response(['access_token' => '', 'expires_in' => 86399])]);

        $this->expectException(ShopifyResponseException::class);
        app(ShopifyAccessToken::class)->for($this->store());
    }

    public function test_stores_without_client_credentials_keep_using_the_static_token(): void
    {
        Http::preventStrayRequests();
        $store = $this->store(['shopify_access_token' => 'static', 'shopify_client_id' => null, 'shopify_client_secret' => null]);

        $this->assertSame('static', app(ShopifyAccessToken::class)->for($store));

        $store->shopify_access_token = null;
        $this->assertTrue($store->missingShopifyCredentials());
        $this->expectException(InvalidArgumentException::class);
        app(ShopifyAccessToken::class)->for($store);
    }

    public function test_an_administrator_can_set_and_remove_client_credentials_without_exposing_the_secret(): void
    {
        $admin = User::factory()->admin()->create();
        $store = $this->store(['shopify_access_token' => 'static', 'shopify_client_id' => null, 'shopify_client_secret' => null]);
        $input = ['slug' => $store->slug, 'label' => $store->label, 'shopify_store' => 'acme', 'delivery_watch_days' => 14];
        $admin->stores()->attach($store);
        $this->actingAs($admin);

        $this->put(route('admin.stores.update', $store), $input + ['shopify_client_id' => 'client'])->assertSessionHasErrors('shopify_client_secret');
        $this->put(route('admin.stores.update', $store), $input + ['shopify_client_id' => 'client', 'shopify_client_secret' => 'top-secret'])->assertSessionHasNoErrors();

        $this->assertTrue($store->refresh()->usesShopifyClientCredentials());
        $this->assertDatabaseMissing('stores', ['shopify_client_secret' => 'top-secret']);
        $this->get(route('admin.stores.edit', $store))->assertOk()->assertDontSee('top-secret');

        $this->put(route('admin.stores.update', $store), $input + ['shopify_client_id' => 'client', 'forget_shopify_client_credentials' => 1])->assertSessionHasNoErrors();
        $this->assertFalse($store->refresh()->usesShopifyClientCredentials());
        $this->assertSame('static', $store->shopify_access_token);
    }

    public function test_the_last_usable_credential_cannot_be_removed_and_one_kind_is_required(): void
    {
        $admin = User::factory()->admin()->create();
        $store = $this->store();
        $admin->stores()->attach($store);
        $this->actingAs($admin);
        $input = ['slug' => $store->slug, 'label' => $store->label, 'shopify_store' => 'acme', 'delivery_watch_days' => 14];

        $this->put(route('admin.stores.update', $store), $input + ['forget_shopify_client_credentials' => 1])->assertSessionHasErrors('forget_shopify_client_credentials');
        $this->post(route('admin.stores.store'), ['slug' => 'new', 'label' => 'New', 'shopify_store' => 'new', 'delivery_watch_days' => 14])->assertSessionHasErrors('shopify_access_token');
        $this->post(route('admin.stores.store'), ['slug' => 'new', 'label' => 'New', 'shopify_store' => 'new', 'delivery_watch_days' => 14, 'shopify_client_id' => 'id', 'shopify_client_secret' => 'secret'])->assertSessionHasNoErrors();

        $this->assertTrue($store->refresh()->usesShopifyClientCredentials());
    }
}
