<?php

namespace Tests\Support;

/** Collected-data and Shopify node fixtures for the sales-to-payments reconciliation. */
trait SalesReconciliationFixtures
{
    private const string ORDER_GID = 'gid://shopify/Order/1';

    /**
     * An order sold and paid in full on 1 October through Shopify Payments, not yet changed.
     *
     * @return array<string, mixed>
     */
    private function collected(): array
    {
        return [
            'order' => [
                'id' => self::ORDER_GID, 'legacyResourceId' => '1', 'name' => '#1001', 'test' => false, 'presentmentCurrencyCode' => 'EUR',
                'totalOutstandingSet' => ['presentmentMoney' => $this->money('0.00')],
                'transactions' => [$this->payment('11', 'SALE', '100.00', '2026-10-01T10:00:00Z')],
                'refunds' => [],
            ],
            'timezone' => 'Europe/Sofia',
            'agreements' => [$this->agreement('1', '2026-10-01T10:00:00Z', 'ORDER', [$this->sale('1', 'ORDER', '100.00')])],
            'sales_complete' => true, 'transactions_complete' => true, 'returns' => [], 'returns_complete' => true,
            'balance' => [$this->ledgerEntry('1', 'CHARGE', '11', '100.00', '3.00', '97.00')], 'balance_complete' => true,
            'payouts' => ['77' => $this->payoutRecord('77', '2026-10-05T00:00:00Z')],
            'notes' => [], 'pages' => 1,
        ];
    }

    /** @return array{amount: string, currencyCode: string} */
    private function money(string $amount, string $currency = 'EUR'): array
    {
        return ['amount' => $amount, 'currencyCode' => $currency];
    }

    /** @return array<string, mixed> */
    private function payment(string $id, string $kind, string $amount, string $at, string $gateway = 'shopify_payments', string $status = 'SUCCESS', string $currency = 'EUR'): array
    {
        return ['id' => 'gid://shopify/OrderTransaction/'.$id, 'kind' => $kind, 'status' => $status, 'gateway' => $gateway, 'test' => false, 'createdAt' => $at, 'processedAt' => $at, 'amountSet' => ['presentmentMoney' => $this->money($amount, $currency)]];
    }

    /** @param list<array<string, mixed>> $sales
     * @return array<string, mixed> */
    private function agreement(string $id, string $at, string $reason, array $sales): array
    {
        return ['id' => 'gid://shopify/SalesAgreement/'.$id, 'happenedAt' => $at, 'reason' => $reason, 'sales' => ['nodes' => $sales, 'pageInfo' => ['hasNextPage' => false]]];
    }

    /** @return array<string, mixed> */
    private function sale(string $id, string $action, string $amount, string $line = 'PRODUCT', string $currency = 'EUR'): array
    {
        return ['id' => 'gid://shopify/Sale/'.$id, 'actionType' => $action, 'lineType' => $line, 'quantity' => $action === 'RETURN' ? -1 : 1, 'totalAmount' => ['presentmentMoney' => $this->money($amount, $currency)]];
    }

    /** @return array<string, mixed> */
    private function ledgerEntry(string $id, string $type, string $source, string $amount, string $fee, string $net, ?string $payout = '77', string $at = '2026-10-01T10:00:00Z'): array
    {
        return ['id' => 'gid://shopify/ShopifyPaymentsBalanceTransaction/'.$id, 'type' => $type, 'test' => false, 'transactionDate' => $at, 'sourceOrderTransactionId' => $source, 'associatedOrder' => ['id' => self::ORDER_GID, 'name' => '#1001'], 'associatedPayout' => ['id' => $payout === null ? null : 'gid://shopify/ShopifyPaymentsPayout/'.$payout], 'amount' => $this->money($amount), 'fee' => $this->money($fee), 'net' => $this->money($net)];
    }

    /** @return array<string, mixed> */
    private function payoutRecord(string $id, string $issuedAt, string $status = 'PAID'): array
    {
        return ['id' => 'gid://shopify/ShopifyPaymentsPayout/'.$id, 'legacyResourceId' => $id, 'issuedAt' => $issuedAt, 'status' => $status, 'transactionType' => 'DEPOSIT', 'net' => $this->money('500.00')];
    }

    /** @return array<string, mixed> */
    private function returnRecord(string $status = 'CLOSED'): array
    {
        return [
            'id' => 'gid://shopify/Return/5', 'name' => '#1001-R1', 'status' => $status, 'createdAt' => '2026-10-08T09:00:00Z', 'return_lines' => [], 'exchange_lines' => [],
            'reverse_lines' => [['dispositions' => [['id' => 'gid://shopify/ReverseFulfillmentOrderDisposition/1', 'type' => 'RESTOCKED', 'quantity' => 1, 'createdAt' => '2026-10-09T09:00:00Z', 'location' => ['name' => 'Sofia']]]]],
        ];
    }
}
