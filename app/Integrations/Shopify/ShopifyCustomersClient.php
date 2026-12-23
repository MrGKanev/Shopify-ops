<?php

namespace App\Integrations\Shopify;

use App\Integrations\Shopify\Contracts\ShopifyCustomers;
use App\Integrations\Shopify\Exceptions\ShopifyGraphqlException;
use App\Models\Store;

class ShopifyCustomersClient implements ShopifyCustomers
{
    public function __construct(
        private readonly ShopifyConnectionReader $connections,
        private readonly ShopifyOrderNormalizer $orderNormalizer,
    ) {}

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function customerLtvCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->connections->orderNodes($store, 'CustomerLtvCandidates', OrderSearch::anyStatus()->createdBetween($store, $startDate, $endDate), 1000);
    }

    /** @return array{orders: list<array<string, mixed>>, customer: array<string, mixed>|null, pages: int, truncated: bool} */
    public function customerOrderHistory(Store $store, string $email): array
    {
        $customer = null;
        $result = $this->connections->orderNodes($store, 'CustomerOrderHistory', OrderSearch::make()->email($email), 20, function (array $node) use (&$customer): array {
            if ($customer === null && isset($node['customer'])) {
                if (! is_array($node['customer'])) {
                    throw new ShopifyGraphqlException([], 'Shopify customer lookup returned an invalid customer.');
                }
                $customer = $node['customer'];
            }

            return $this->orderNormalizer->normalize($node);
        });

        return ['orders' => $result['orders'], 'customer' => $customer, 'pages' => $result['pages'], 'truncated' => $result['truncated']];
    }

    /**
     * Compact per-order history for fulfillment context: purchased SKUs and whether the line items were fully read.
     *
     * @return array{orders: list<array{name: string, created_at: string, cancelled: bool, test: bool, customer_id: string, skus: list<string>, lines_complete: bool}>, pages: int, truncated: bool}
     */
    public function customerFulfillmentHistory(Store $store, string $email): array
    {
        $orders = [];
        $result = $this->connections->orderNodes($store, 'CustomerFulfillmentHistory', OrderSearch::anyStatus()->email($email), 40, function (array $node) use (&$orders): array {
            $lines = $node['lineItems'] ?? null;
            if (! is_array($lines) || ! is_array($lines['edges'] ?? null)) {
                throw new ShopifyGraphqlException([], 'Shopify customer history returned an unexpected response shape.');
            }
            $skus = [];
            foreach ($lines['edges'] as $edge) {
                $sku = is_array($edge['node'] ?? null) ? ($edge['node']['sku'] ?? null) : null;
                if (is_string($sku) && trim($sku) !== '') {
                    $skus[mb_strtolower(trim($sku))] = true;
                }
            }

            $orders[] = [
                'name' => (string) ($node['name'] ?? ''),
                'created_at' => (string) ($node['createdAt'] ?? ''),
                'cancelled' => ($node['cancelledAt'] ?? null) !== null,
                'test' => ($node['test'] ?? false) === true,
                'customer_id' => is_array($node['customer'] ?? null) ? (string) ($node['customer']['id'] ?? '') : '',
                'skus' => array_map('strval', array_keys($skus)),
                'lines_complete' => ($lines['pageInfo']['hasNextPage'] ?? true) === false,
            ];

            return $orders[array_key_last($orders)];
        });

        return ['orders' => $orders, 'pages' => $result['pages'], 'truncated' => $result['truncated']];
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function consentAuditCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->connections->orderNodes($store, 'ConsentAuditCandidates', $this->connections->paidOrdersCreated($store, $startDate, $endDate), map: function (array $node): array {
            $customer = is_array($node['customer'] ?? null) ? $node['customer'] : [];

            return [
                ...$this->orderNormalizer->normalize($node),
                'customer_email_consent' => is_scalar($customer['emailMarketingConsent']['marketingState'] ?? null) ? strtolower((string) $customer['emailMarketingConsent']['marketingState']) : '',
                'customer_sms_consent' => is_scalar($customer['smsMarketingConsent']['marketingState'] ?? null) ? strtolower((string) $customer['smsMarketingConsent']['marketingState']) : '',
            ];
        });
    }
}
