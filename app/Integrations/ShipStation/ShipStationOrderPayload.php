<?php

namespace App\Integrations\ShipStation;

use App\Domain\Orders\PhoneNumberValidator;

/**
 * Maps a normalized Shopify order to the ShipStation createorder payload.
 */
class ShipStationOrderPayload
{
    public function __construct(private readonly PhoneNumberValidator $phones = new PhoneNumberValidator) {}

    /**
     * @param  array<string, mixed>  $shopifyOrder
     * @return array<string, mixed>
     */
    public function build(array $shopifyOrder): array
    {
        $items = [];

        foreach (is_array($shopifyOrder['line_items'] ?? null) ? $shopifyOrder['line_items'] : [] as $lineItem) {
            if (! is_array($lineItem) || (int) ($lineItem['current_quantity'] ?? $lineItem['quantity'] ?? 1) <= 0) {
                continue;
            }

            $items[] = [
                'lineItemKey' => (string) ($lineItem['id'] ?? ''),
                'name' => $lineItem['title'] ?? '',
                'sku' => $lineItem['sku'] ?? null,
                'quantity' => (int) ($lineItem['current_quantity'] ?? $lineItem['quantity'] ?? 1),
                'unitPrice' => (float) ($lineItem['price'] ?? 0),
            ];
        }

        $shippingAmount = 0.0;

        foreach (is_array($shopifyOrder['shipping_lines'] ?? null) ? $shopifyOrder['shipping_lines'] : [] as $shippingLine) {
            $shippingAmount += is_array($shippingLine) ? (float) ($shippingLine['price'] ?? 0) : 0.0;
        }

        return [
            'orderKey' => (string) ($shopifyOrder['admin_graphql_api_id'] ?? $shopifyOrder['id'] ?? $shopifyOrder['order_number'] ?? $shopifyOrder['name'] ?? ''),
            'orderNumber' => (string) ($shopifyOrder['order_number'] ?? $shopifyOrder['name'] ?? ''),
            'orderDate' => $shopifyOrder['created_at'] ?? now()->toIso8601String(),
            'orderStatus' => 'awaiting_shipment',
            'customerEmail' => $shopifyOrder['email'] ?? null,
            'customerUsername' => $shopifyOrder['email'] ?? null,
            'billTo' => $this->address($shopifyOrder['billing_address'] ?? null),
            'shipTo' => $this->address($shopifyOrder['shipping_address'] ?? $shopifyOrder['billing_address'] ?? null),
            'items' => $items,
            'amountPaid' => (float) ($shopifyOrder['total_price'] ?? 0),
            'taxAmount' => (float) ($shopifyOrder['total_tax'] ?? 0),
            'shippingAmount' => $shippingAmount,
            'requestedShippingService' => implode(', ', array_unique(array_filter(array_map(fn (mixed $line): string => (string) ($line['title'] ?? ''), $shopifyOrder['shipping_lines'] ?? [])))),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function address(mixed $address): array
    {
        $address = is_array($address) ? $address : [];
        $name = trim(($address['first_name'] ?? '').' '.($address['last_name'] ?? ''));
        $country = $address['country_code'] ?? $address['country'] ?? null;
        $phone = $address['phone'] ?? null;

        return [
            'name' => $name !== '' ? $name : (is_scalar($address['name'] ?? null) ? (string) $address['name'] : ''),
            'company' => $address['company'] ?? null,
            'street1' => $address['address1'] ?? null,
            'street2' => $address['address2'] ?? null,
            'city' => $address['city'] ?? null,
            'state' => $address['province_code'] ?? $address['province'] ?? null,
            'postalCode' => $address['zip'] ?? null,
            'country' => $country,
            'phone' => is_string($phone) && is_string($country) ? ($this->phones->toE164($phone, $country) ?? $phone) : $phone,
        ];
    }
}
