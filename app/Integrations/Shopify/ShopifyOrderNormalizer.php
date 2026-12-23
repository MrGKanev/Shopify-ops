<?php

namespace App\Integrations\Shopify;

use App\Integrations\Concerns\NormalizesShopifyValues;
use UnexpectedValueException;

/**
 * Maps a GraphQL Order node to the legacy REST order shape; only the fields the query selected are emitted.
 */
class ShopifyOrderNormalizer
{
    use NormalizesShopifyValues;

    public function __construct(
        private readonly ShopifyAddressNormalizer $addresses = new ShopifyAddressNormalizer,
        private readonly ShopifyLineItemNormalizer $lineItems = new ShopifyLineItemNormalizer,
        private readonly ShopifyFulfillmentNormalizer $fulfillments = new ShopifyFulfillmentNormalizer,
        private readonly ShopifyRefundNormalizer $refunds = new ShopifyRefundNormalizer,
        private readonly ShopifyOrderRiskNormalizer $risk = new ShopifyOrderRiskNormalizer,
        private readonly ShopifyOrderAttributionNormalizer $attribution = new ShopifyOrderAttributionNormalizer,
    ) {}

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    public function normalize(array $node): array
    {
        $name = (string) ($node['name'] ?? '');

        $order = [
            'id' => $this->legacyId($node['legacyResourceId'] ?? null, $node['id'] ?? null),
            'order_number' => $this->orderNumber($name),
            'name' => $name,
            'created_at' => $node['createdAt'] ?? '',
            'cancelled_at' => $node['cancelledAt'] ?? null,
            'email' => $node['email'] ?? '',
            'financial_status' => mb_strtolower((string) ($node['displayFinancialStatus'] ?? '')),
            'fulfillment_status' => $this->fulfillmentStatus($node['displayFulfillmentStatus'] ?? null),
            'total_price' => $node['totalPriceSet']['shopMoney']['amount'] ?? '0.00',
            'admin_graphql_api_id' => $node['id'] ?? '',
        ];

        if (array_key_exists('currencyCode', $node['totalPriceSet']['shopMoney'] ?? [])) {
            $order['currency'] = $node['totalPriceSet']['shopMoney']['currencyCode'];
        }

        if (array_key_exists('processedAt', $node)) {
            $order['processed_at'] = $this->nullableString($node['processedAt'], 'processedAt');
        }

        if (array_key_exists('closedAt', $node)) {
            $order['closed_at'] = $this->nullableString($node['closedAt'], 'closedAt');
        }

        if (array_key_exists('cancelReason', $node)) {
            $cancelReason = $this->nullableString($node['cancelReason'], 'cancelReason');
            $order['cancel_reason'] = $cancelReason === null ? null : mb_strtolower($cancelReason);
        }

        if (array_key_exists('risk', $node)) {
            $order += $this->risk->normalize($node['risk']);
        }

        if (array_key_exists('shippingAddress', $node)) {
            $order['shipping_address'] = $this->addresses->normalize($node['shippingAddress'] ?? null);
        }

        if (isset($node['shippingLines']['nodes'])) {
            $order['shipping_lines'] = array_map(fn (array $line): array => [
                'title' => (string) ($line['title'] ?? ''),
                'price' => $line['originalPriceSet']['shopMoney']['amount'] ?? '0.00',
            ], $node['shippingLines']['nodes']);
        }

        if (array_key_exists('billingAddress', $node)) {
            $order['billing_address'] = $this->addresses->normalize($node['billingAddress'] ?? null);
        }

        if (array_key_exists('note', $node)) {
            $order['note'] = $this->nullableString($node['note'], 'note') ?? '';
        }

        if (array_key_exists('tags', $node)) {
            $order['tags'] = $this->normalizeTags($node['tags']);
        }

        if (isset($node['lineItems']['nodes']) && is_array($node['lineItems']['nodes'])) {
            $order['line_items'] = array_values(array_map(
                $this->lineItems->normalize(...),
                array_filter($node['lineItems']['nodes'], is_array(...)),
            ));
        }

        if (array_key_exists('fulfillments', $node)) {
            $order['fulfillments'] = $this->fulfillments->normalizeAll($node['fulfillments']);
        }

        if (array_key_exists('refunds', $node)) {
            $order['refunds'] = $this->refunds->normalizeAll($node['refunds']);
        }

        if (isset($node['discountApplications']['nodes']) && is_array($node['discountApplications']['nodes'])) {
            $order['discount_codes'] = $this->attribution->discountCodes($node['discountApplications']['nodes']);
        }

        if (array_key_exists('customAttributes', $node) && is_array($node['customAttributes'])) {
            $order['note_attributes'] = array_values(array_map(
                fn (mixed $attribute): array => is_array($attribute) ? ['key' => (string) ($attribute['key'] ?? ''), 'value' => (string) ($attribute['value'] ?? '')] : ['key' => '', 'value' => ''],
                $node['customAttributes'],
            ));
        }

        if (array_key_exists('customerJourneySummary', $node)) {
            $order['customer_journey'] = $this->attribution->customerJourney(is_array($node['customerJourneySummary'] ?? null) ? $node['customerJourneySummary'] : []);
        }

        if (array_key_exists('sourceName', $node)) {
            $order['source_name'] = $this->nullableString($node['sourceName'], 'sourceName') ?? '';
        }

        if (array_key_exists('app', $node)) {
            $order['app_name'] = is_array($node['app'] ?? null) ? (string) ($node['app']['name'] ?? '') : '';
        }

        if (isset($node['currentTotalPriceSet']['shopMoney']['amount'])) {
            $order['current_total_price'] = $node['currentTotalPriceSet']['shopMoney']['amount'];
        }

        if (array_key_exists('edited', $node)) {
            $order['edited'] = (bool) ($node['edited'] ?? false);
        }

        if (array_key_exists('test', $node)) {
            $order['test'] = (bool) ($node['test'] ?? false);
        }

        if (array_key_exists('paymentGatewayNames', $node) && is_array($node['paymentGatewayNames'])) {
            $order['payment_gateway_names'] = array_values($node['paymentGatewayNames']);
        }

        if (array_key_exists('poNumber', $node)) {
            $order['po_number'] = $this->nullableString($node['poNumber'], 'poNumber') ?? '';
        }

        if (array_key_exists('confirmationNumber', $node)) {
            $order['confirmation_number'] = $this->nullableString($node['confirmationNumber'], 'confirmationNumber') ?? '';
        }

        if (array_key_exists('statusPageUrl', $node)) {
            $order['status_page_url'] = $this->nullableString($node['statusPageUrl'], 'statusPageUrl') ?? '';
        }

        if (array_key_exists('customerLocale', $node)) {
            $order['customer_locale'] = $this->nullableString($node['customerLocale'], 'customerLocale') ?? '';
        }

        return $order;
    }

    private function orderNumber(string $name): int|string
    {
        $number = ltrim(trim($name), '#');

        return ctype_digit($number) ? (int) $number : $number;
    }

    private function fulfillmentStatus(mixed $status): ?string
    {
        return match ($normalized = mb_strtolower((string) ($status ?? ''))) {
            '', 'unfulfilled' => null,
            'partially_fulfilled' => 'partial',
            default => $normalized,
        };
    }

    /** @return list<string> */
    private function normalizeTags(mixed $tags): array
    {
        if (! is_array($tags) || ! array_is_list($tags)) {
            throw new UnexpectedValueException('Shopify returned an invalid tags collection.');
        }

        $normalized = [];

        foreach ($tags as $tag) {
            $normalized[] = $this->nullableString($tag, 'tag') ?? '';
        }

        return $normalized;
    }
}
