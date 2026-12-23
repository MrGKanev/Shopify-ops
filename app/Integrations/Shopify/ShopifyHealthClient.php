<?php

namespace App\Integrations\Shopify;

use App\Domain\Reports\Concerns\NormalizesText;
use App\Integrations\Shopify\Contracts\ShopifyHealth;
use App\Integrations\Shopify\Exceptions\ShopifyGraphqlException;
use App\Models\Store;

class ShopifyHealthClient implements ShopifyHealth
{
    use NormalizesText;

    public function __construct(private readonly ShopifyGraphqlTransport $transport) {}

    /** @return array{shop_name: string, timezone: string, scopes: list<string>, requested_version: string, returned_version: string} */
    public function healthCheck(Store $store): array
    {
        $result = $this->transport->graphql($store, ShopifyQueries::get('ShopifyHealth'));
        $shop = $result['data']['shop'] ?? null;
        $accessScopes = $result['data']['currentAppInstallation']['accessScopes'] ?? null;

        if (! is_array($shop) || ! is_array($accessScopes)) {
            throw new ShopifyGraphqlException([], 'Shopify health check returned an unexpected response shape.');
        }

        $scopes = [];
        foreach ($accessScopes as $scope) {
            if (is_array($scope) && is_string($scope['handle'] ?? null) && trim($scope['handle']) !== '') {
                $scopes[] = trim($scope['handle']);
            }
        }

        return [
            'shop_name' => $this->text($shop['name'] ?? null),
            'timezone' => is_string($shop['ianaTimezone'] ?? null) ? trim($shop['ianaTimezone']) : '',
            'scopes' => array_values(array_unique($scopes)),
            'requested_version' => ShopifyGraphqlTransport::API_VERSION,
            'returned_version' => $this->transport->lastResponseApiVersion(),
        ];
    }
}
