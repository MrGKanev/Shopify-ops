<?php

namespace App\Integrations\Shopify;

use App\Integrations\Shopify\Contracts\ShopifyPayments;
use App\Integrations\Shopify\Exceptions\ShopifyGraphqlException;
use App\Models\Store;

class ShopifyPaymentsClient implements ShopifyPayments
{
    public function __construct(
        private readonly ShopifyGraphqlTransport $transport,
        private readonly ShopifyConnectionReader $connections,
        private readonly ShopifyOrderNormalizer $orderNormalizer,
        private readonly ShopifyPaymentNormalizer $paymentNormalizer,
    ) {}

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function taxAuditCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->connections->orderNodes($store, 'TaxAuditCandidates', $this->connections->paidOrdersCreated($store, $startDate, $endDate), map: fn (array $node): array => [
            ...$this->orderNormalizer->normalize($node),
            'total_tax' => $node['totalTaxSet']['shopMoney']['amount'] ?? '0',
            'customer_tax_exempt' => ($node['customer']['taxExempt'] ?? false) === true,
        ]);
    }

    /** @return array{disputes: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function openDisputes(Store $store): array
    {
        $result = $this->transport->paginateGraphql($store, ShopifyQueries::get('OpenDisputes'), 'disputes', ['search' => 'status:NEEDS_RESPONSE OR status:UNDER_REVIEW'], 20);
        $disputes = [];
        foreach ($this->connections->nodes($result['edges'], 'OpenDisputes') as $node) {
            $disputes[] = $this->paymentNormalizer->dispute($node);
        }

        return ['disputes' => $disputes, 'pages' => $result['pages'], 'truncated' => $result['truncated']];
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function repeatRefundCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->refundCandidates($store, OrderSearch::anyStatus()->refundedOrPartiallyRefunded()->createdBetween($store, $startDate, $endDate));
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function refundTrackerCandidates(Store $store, string $startDate, string $endDate): array
    {
        return $this->repeatRefundCandidates($store, $startDate, $endDate);
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function returnedItemCandidates(Store $store, string $startDate): array
    {
        return $this->refundCandidates($store, OrderSearch::anyStatus()->refundedOrPartiallyRefunded()->updatedSince($store, $startDate));
    }

    /**
     * Orders that Shopify reports as authorized, partially paid or expired, with their transactions.
     * Payment terms need read_payment_terms; without it the orders are read again without them.
     *
     * @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool, terms_available: bool}
     */
    public function authorizationExposureCandidates(Store $store): array
    {
        $variables = ['search' => '(financial_status:authorized OR financial_status:partially_paid OR financial_status:expired) -status:cancelled', 'withTerms' => true];
        try {
            $result = $this->transport->paginateGraphql($store, ShopifyQueries::get('AuthorizationExposureOrders'), 'orders', $variables, 40);
        } catch (ShopifyGraphqlException $exception) {
            if (! in_array('ACCESS_DENIED', array_map(fn (array $error): mixed => $error['extensions']['code'] ?? null, $exception->errors()), true)) {
                throw $exception;
            }
            $variables['withTerms'] = false;
            $result = $this->transport->paginateGraphql($store, ShopifyQueries::get('AuthorizationExposureOrders'), 'orders', $variables, 40);
        }

        return ['orders' => iterator_to_array($this->connections->nodes($result['edges'], 'AuthorizationExposureOrders'), false), 'pages' => $result['pages'], 'truncated' => $result['truncated'], 'terms_available' => $variables['withTerms']];
    }

    /** @return array{gift_cards: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function giftCardCandidates(Store $store): array
    {
        $result = $this->transport->paginateGraphql($store, ShopifyQueries::get('GiftCardCandidates'), 'giftCards', maxPages: 1000);
        $giftCards = [];

        foreach ($this->connections->nodes($result['edges'], 'GiftCardCandidates') as $node) {
            $giftCards[] = $this->paymentNormalizer->giftCard($node);
        }

        return ['gift_cards' => $giftCards, 'pages' => $result['pages'], 'truncated' => $result['truncated']];
    }

    /** @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool} */
    private function refundCandidates(Store $store, OrderSearch $search): array
    {
        return $this->connections->orderNodes($store, 'RepeatRefundCandidates', $search, map: function (array $node): ?array {
            $order = $this->orderNormalizer->normalize($node);

            if (! in_array($order['financial_status'], ['refunded', 'partially_refunded'], true)) {
                return null;
            }

            $order['refunds'] = $this->paymentNormalizer->refunds($node['refunds'] ?? null);

            return $order;
        });
    }
}
