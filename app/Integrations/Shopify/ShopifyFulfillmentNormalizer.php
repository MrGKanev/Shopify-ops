<?php

namespace App\Integrations\Shopify;

use App\Integrations\Concerns\NormalizesShopifyValues;
use UnexpectedValueException;

/**
 * Maps GraphQL fulfillments (tracking and fulfilled line items) to the legacy REST fulfillment shape.
 */
class ShopifyFulfillmentNormalizer
{
    use NormalizesShopifyValues;

    public function __construct(private readonly ShopifyLineItemNormalizer $lineItems = new ShopifyLineItemNormalizer) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function normalizeAll(mixed $fulfillments): array
    {
        if (! is_array($fulfillments) || ! array_is_list($fulfillments)) {
            throw new UnexpectedValueException('Shopify returned an invalid fulfillments collection.');
        }

        $normalized = [];

        foreach ($fulfillments as $fulfillment) {
            if (! is_array($fulfillment)) {
                throw new UnexpectedValueException('Shopify returned an invalid fulfillment.');
            }

            $normalized[] = $this->normalize($fulfillment);
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $fulfillment
     * @return array<string, mixed>
     */
    public function normalize(array $fulfillment): array
    {
        $trackingInfo = array_values(array_filter(
            is_array($fulfillment['trackingInfo'] ?? null) ? $fulfillment['trackingInfo'] : [],
            is_array(...),
        ));
        $firstTracking = $trackingInfo[0] ?? [];

        $lineItems = [];

        if (array_key_exists('fulfillmentLineItems', $fulfillment)) {
            $connection = $fulfillment['fulfillmentLineItems'];

            if (! is_array($connection) || ! is_array($connection['edges'] ?? null)) {
                throw new UnexpectedValueException('Shopify returned an invalid fulfillment line items connection.');
            }

            foreach ($connection['edges'] as $edge) {
                if (! is_array($edge)
                    || ! is_array($edge['node'] ?? null)
                    || ! is_array($edge['node']['lineItem'] ?? null)) {
                    throw new UnexpectedValueException('Shopify returned an invalid fulfillment line item.');
                }

                $lineItem = $this->lineItems->normalize($edge['node']['lineItem']);
                $lineItem['quantity'] = (int) ($edge['node']['quantity'] ?? $lineItem['quantity']);
                $lineItems[] = $lineItem;
            }
        }

        return [
            'id' => $this->legacyId($fulfillment['legacyResourceId'] ?? null, $fulfillment['id'] ?? null),
            'admin_graphql_api_id' => $fulfillment['id'] ?? '',
            'created_at' => $fulfillment['createdAt'] ?? '',
            'status' => mb_strtolower((string) ($fulfillment['status'] ?? '')),
            'display_status' => mb_strtolower((string) ($fulfillment['displayStatus'] ?? '')),
            'shipment_status' => mb_strtolower((string) ($fulfillment['displayStatus'] ?? '')),
            'in_transit_at' => $this->nullableString($fulfillment['inTransitAt'] ?? null, 'inTransitAt'),
            'delivered_at' => $this->nullableString($fulfillment['deliveredAt'] ?? null, 'deliveredAt'),
            'estimated_delivery_at' => $this->nullableString($fulfillment['estimatedDeliveryAt'] ?? null, 'estimatedDeliveryAt'),
            'tracking_company' => $firstTracking['company'] ?? '',
            'tracking_number' => $firstTracking['number'] ?? '',
            'tracking_url' => $firstTracking['url'] ?? '',
            'tracking_numbers' => array_values(array_filter(array_map(
                fn (array $tracking): mixed => $tracking['number'] ?? '',
                $trackingInfo,
            ))),
            'tracking_urls' => array_values(array_filter(array_map(
                fn (array $tracking): mixed => $tracking['url'] ?? '',
                $trackingInfo,
            ))),
            'line_items' => $lineItems,
        ];
    }
}
