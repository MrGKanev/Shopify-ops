<?php

namespace App\Integrations\Shopify;

use App\Integrations\Concerns\NormalizesShopifyValues;

/**
 * Maps a GraphQL LineItem to the legacy REST line item shape.
 */
class ShopifyLineItemNormalizer
{
    use NormalizesShopifyValues;

    /**
     * @param  array<string, mixed>  $lineItem
     * @return array<string, mixed>
     */
    public function normalize(array $lineItem): array
    {
        $normalized = [
            'id' => $this->legacyId(null, $lineItem['id'] ?? null),
            'title' => $lineItem['title'] ?? $lineItem['name'] ?? '',
            'name' => $lineItem['name'] ?? $lineItem['title'] ?? '',
            'sku' => $lineItem['sku'] ?? '',
            'quantity' => (int) ($lineItem['quantity'] ?? 0),
            'variant_title' => $lineItem['variantTitle'] ?? null,
            'price' => $lineItem['originalUnitPriceSet']['shopMoney']['amount'] ?? '0.00',
            'admin_graphql_api_id' => $lineItem['id'] ?? '',
        ];

        if (array_key_exists('currentQuantity', $lineItem)) {
            $normalized['current_quantity'] = (int) $lineItem['currentQuantity'];
        }

        if (array_key_exists('vendor', $lineItem)) {
            $normalized['vendor'] = $lineItem['vendor'];
        }
        if (array_key_exists('unfulfilledQuantity', $lineItem)) {
            $normalized['fulfillable_quantity'] = (int) $lineItem['unfulfilledQuantity'];
        }

        return $normalized;
    }
}
