<?php

namespace App\Integrations\Shopify;

use App\Integrations\Concerns\ConfiguresIntegrationRequests;
use App\Integrations\Shopify\Exceptions\ShopifyResponseException;
use App\Models\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;

/**
 * The Admin API token of a store: a short-lived client-credentials token when the store has app client
 * credentials, otherwise the stored long-lived access token.
 */
class ShopifyAccessToken
{
    use ConfiguresIntegrationRequests;

    private const int EXPIRY_MARGIN_SECONDS = 300;

    public function for(Store $store): string
    {
        if (! $store->usesShopifyClientCredentials()) {
            $token = (string) $store->shopify_access_token;

            return $token !== '' ? $token : throw new InvalidArgumentException('The Shopify access token is missing.');
        }

        $cached = Cache::get($this->cacheKey($store));
        if (is_string($cached)) {
            return Crypt::decryptString($cached);
        }

        $shop = (string) $store->shopify_store;
        if (preg_match('/\A[a-z0-9][a-z0-9-]*\z/', $shop) !== 1) {
            throw new InvalidArgumentException('The Shopify store identifier is invalid.');
        }
        $response = $this->checkedResponse($this->integrationRequest("https://{$shop}.myshopify.com")
            ->withoutRedirecting()
            ->asForm()
            ->post('/admin/oauth/access_token', [
                'grant_type' => 'client_credentials',
                'client_id' => (string) $store->shopify_client_id,
                'client_secret' => (string) $store->shopify_client_secret,
            ]));
        $token = $response->json('access_token');
        $lifetime = $response->json('expires_in');
        if (! is_string($token) || $token === '' || ! is_int($lifetime) || $lifetime <= self::EXPIRY_MARGIN_SECONDS) {
            throw new ShopifyResponseException('Shopify did not return a usable access token.');
        }
        Cache::put($this->cacheKey($store), Crypt::encryptString($token), $lifetime - self::EXPIRY_MARGIN_SECONDS);

        return $token;
    }

    /** Drops a cached token that Shopify rejected, so the next request asks for a new one. */
    public function forget(Store $store): void
    {
        Cache::forget($this->cacheKey($store));
    }

    /** Changing the shop or either credential starts a new cache entry. */
    private function cacheKey(Store $store): string
    {
        return 'shopify-token:'.hash('sha256', $store->shopify_store.'|'.$store->shopify_client_id.'|'.$store->shopify_client_secret);
    }
}
