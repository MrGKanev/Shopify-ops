<?php

namespace App\Integrations\Shopify;

use App\Integrations\Concerns\NormalizesShopifyValues;
use UnexpectedValueException;

/**
 * Maps GraphQL refunds and their transactions to the legacy REST refund shape.
 *
 * Order queries (e.g. FindOrderByName) do not request refundLineItems, so no refund_line_items key is emitted:
 * an empty list would wrongly read as "no items refunded". Reports that need refunded items fetch them with
 * RepeatRefundCandidates and normalize them in ShopifyPaymentNormalizer::refunds().
 */
class ShopifyRefundNormalizer
{
    use NormalizesShopifyValues;

    /**
     * @return list<array<string, mixed>>
     */
    public function normalizeAll(mixed $refunds): array
    {
        if (! is_array($refunds) || ! array_is_list($refunds)) {
            throw new UnexpectedValueException('Shopify returned an invalid refunds collection.');
        }

        $normalized = [];

        foreach ($refunds as $refund) {
            if (! is_array($refund)) {
                throw new UnexpectedValueException('Shopify returned an invalid refund.');
            }

            $transactions = $this->transactions($refund['transactions']['nodes'] ?? []);

            $normalized[] = [
                'id' => $this->legacyId($refund['legacyResourceId'] ?? null, $refund['id'] ?? null),
                'admin_graphql_api_id' => $refund['id'] ?? '',
                'created_at' => $refund['createdAt'] ?? '',
                'note' => $this->nullableString($refund['note'] ?? null, 'refund note') ?? '',
                'total_refunded' => $refund['totalRefundedSet']['shopMoney']['amount'] ?? '0.00',
                'transactions' => $transactions,
            ];
        }

        return $normalized;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function transactions(mixed $transactions): array
    {
        if (! is_array($transactions) || ! array_is_list($transactions)) {
            throw new UnexpectedValueException('Shopify returned an invalid refund transactions collection.');
        }

        $normalized = [];

        foreach ($transactions as $transaction) {
            if (! is_array($transaction)) {
                throw new UnexpectedValueException('Shopify returned an invalid refund transaction.');
            }

            $normalizedTransaction = [
                'id' => $this->legacyId(null, $transaction['id'] ?? null),
                'kind' => mb_strtolower((string) ($transaction['kind'] ?? '')),
                'status' => mb_strtolower((string) ($transaction['status'] ?? '')),
                'amount' => $transaction['amountSet']['shopMoney']['amount'] ?? '0.00',
                'admin_graphql_api_id' => $transaction['id'] ?? '',
            ];

            if (array_key_exists('currencyCode', $transaction['amountSet']['shopMoney'] ?? [])) {
                $normalizedTransaction['currency'] = $transaction['amountSet']['shopMoney']['currencyCode'];
            }

            $normalized[] = $normalizedTransaction;
        }

        return $normalized;
    }
}
