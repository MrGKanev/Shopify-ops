<?php

namespace Tests\Support;

use App\Integrations\Shopify\ShopifyGraphqlTransport;
use App\Integrations\Shopify\ShopifyHealthClient;
use App\Integrations\Shopify\ShopifyOrdersClient;
use App\Models\Store;

/** Builds the real Shopify clients and an unsaved store with fake credentials for client-level tests. */
trait BuildsShopifyClients
{
    private function ordersClient(): ShopifyOrdersClient
    {
        return app(ShopifyOrdersClient::class);
    }

    private function healthClient(): ShopifyHealthClient
    {
        return app(ShopifyHealthClient::class);
    }

    private function transport(): ShopifyGraphqlTransport
    {
        return app(ShopifyGraphqlTransport::class);
    }

    private function store(): Store
    {
        return Store::factory()->make([
            'shopify_store' => 'acme',
            'shopify_access_token' => 'shpat_test-token',
        ]);
    }
}
