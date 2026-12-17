<?php

namespace App\Integrations\Shopify;

use App\Integrations\Shopify\Contracts\ShopifyTransport;
use App\Models\Store;
use Carbon\CarbonImmutable;
use Throwable;
use UnexpectedValueException;

/**
 * Read-only collector for the sales, payment, return and payout records of one order.
 */
class ShopifyOrderReconciliation
{
    private const int MAX_PAGES = 20;

    private const int TRANSACTION_LIMIT = 100;

    private const int REFUND_LIMIT = 50;

    public function __construct(private readonly ShopifyTransport $transport, private readonly ShopifyReturns $returns, private readonly ShopifyPayouts $payouts) {}

    /**
     * @return array{order: array<string, mixed>|null, timezone: string, agreements: list<array<string, mixed>>, sales_complete: bool, transactions_complete: bool, returns: list<array<string, mixed>>, returns_complete: bool, balance: list<array<string, mixed>>, balance_complete: bool, payouts: array<int|string, array<string, mixed>>, notes: list<string>, pages: int}
     */
    public function collect(Store $store, string $orderNumber): array
    {
        if (preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $orderNumber) !== 1) {
            throw new UnexpectedValueException('A valid order number is required.');
        }
        $response = $this->transport->graphql($store, ShopifyQueries::get('ReconciliationOrderSearch'), ['query' => 'status:any name:'.$orderNumber]);
        $timezone = data_get($response, 'data.shop.ianaTimezone');
        $nodes = data_get($response, 'data.orders.nodes');
        if (! is_string($timezone) || ! in_array($timezone, timezone_identifiers_list(), true) || ! is_array($nodes)) {
            throw new UnexpectedValueException('Shopify did not confirm the order lookup.');
        }
        $matches = array_values(array_filter($nodes, fn (mixed $node): bool => is_array($node) && ltrim((string) ($node['name'] ?? ''), '#') === $orderNumber));
        if (count($matches) > 1 || data_get($response, 'data.orders.pageInfo.hasNextPage') === true) {
            throw new UnexpectedValueException('The order number does not identify exactly one order.');
        }
        $data = $this->emptyResult($timezone);
        $data['pages'] = 1;
        if ($matches === []) {
            return $data;
        }
        $id = (string) ($matches[0]['id'] ?? '');
        if (preg_match('~\Agid://shopify/Order/[0-9]+\z~', $id) !== 1) {
            throw new UnexpectedValueException('Shopify returned an invalid order identity.');
        }

        return $this->collectOrder($store, $id, $data, includeLedger: true);
    }

    /**
     * @return array{timezone: string, orders: list<string>, truncated: bool}
     */
    public function periodCandidates(Store $store, CarbonImmutable $start): array
    {
        $response = $this->transport->graphql($store, ShopifyQueries::get('ReconciliationPeriodOrders'), [
            'query' => "status:any updated_at:>='".$start->utc()->toIso8601ZuluString()."'",
        ]);
        $timezone = data_get($response, 'data.shop.ianaTimezone');
        $nodes = data_get($response, 'data.orders.nodes');
        $truncated = data_get($response, 'data.orders.pageInfo.hasNextPage');
        if (! is_string($timezone) || ! in_array($timezone, timezone_identifiers_list(), true) || ! is_array($nodes) || ! is_bool($truncated)) {
            throw new UnexpectedValueException('Shopify did not confirm the candidate order lookup.');
        }

        $ids = [];
        foreach ($nodes as $node) {
            $id = data_get($node, 'id');
            if (! is_string($id) || preg_match('~\Agid://shopify/Order/[0-9]+\z~', $id) !== 1 || isset($ids[$id])) {
                throw new UnexpectedValueException('Shopify returned an invalid period order identity.');
            }
            $ids[$id] = true;
        }

        return ['timezone' => $timezone, 'orders' => array_keys($ids), 'truncated' => $truncated];
    }

    /** @return array{order: array<string, mixed>|null, timezone: string, agreements: list<array<string, mixed>>, sales_complete: bool, transactions_complete: bool, returns: list<array<string, mixed>>, returns_complete: bool, balance: list<array<string, mixed>>, balance_complete: bool, payouts: array<int|string, array<string, mixed>>, notes: list<string>, pages: int} */
    public function historicalOrder(Store $store, string $id, string $timezone): array
    {
        return $this->collectOrder($store, $id, $this->emptyResult($timezone), includeLedger: false);
    }

    /**
     * @return array{order: null, timezone: string, agreements: list<array<string, mixed>>, sales_complete: bool, transactions_complete: bool, returns: list<array<string, mixed>>, returns_complete: bool, balance: list<array<string, mixed>>, balance_complete: bool, payouts: array<int|string, array<string, mixed>>, notes: list<string>, pages: int}
     */
    private function emptyResult(string $timezone): array
    {
        return ['order' => null, 'timezone' => $timezone, 'agreements' => [], 'sales_complete' => false, 'transactions_complete' => false, 'returns' => [], 'returns_complete' => false, 'balance' => [], 'balance_complete' => false, 'payouts' => [], 'notes' => [], 'pages' => 0];
    }

    /**
     * @param  array{order: array<string, mixed>|null, timezone: string, agreements: list<array<string, mixed>>, sales_complete: bool, transactions_complete: bool, returns: list<array<string, mixed>>, returns_complete: bool, balance: list<array<string, mixed>>, balance_complete: bool, payouts: array<int|string, array<string, mixed>>, notes: list<string>, pages: int}  $data
     * @return array{order: array<string, mixed>|null, timezone: string, agreements: list<array<string, mixed>>, sales_complete: bool, transactions_complete: bool, returns: list<array<string, mixed>>, returns_complete: bool, balance: list<array<string, mixed>>, balance_complete: bool, payouts: array<int|string, array<string, mixed>>, notes: list<string>, pages: int}
     */
    private function collectOrder(Store $store, string $id, array $data, bool $includeLedger): array
    {
        $order = data_get($this->transport->graphql($store, ShopifyQueries::get('ReconciliationOrder'), ['id' => $id]), 'data.order');
        $data['pages']++;
        if (! is_array($order) || ($order['id'] ?? null) !== $id || ! ctype_digit((string) ($order['legacyResourceId'] ?? '')) || ! is_array($order['transactions'] ?? null) || ! is_array($order['refunds'] ?? null)) {
            throw new UnexpectedValueException('Shopify returned an incomplete order.');
        }
        $data['order'] = $order;
        $data['transactions_complete'] = count($order['transactions']) < self::TRANSACTION_LIMIT && count($order['refunds']) < self::REFUND_LIMIT
            && array_all($order['refunds'], fn (mixed $refund): bool => data_get($refund, 'transactions.pageInfo.hasNextPage') === false);
        if (! $data['transactions_complete']) {
            $data['notes'][] = 'Payment transaction or refund coverage was truncated.';
        }

        $data = [...$data, ...$this->agreements($store, $order['id'])];
        if (! $data['sales_complete']) {
            $data['notes'][] = 'Sales record coverage was truncated.';
        }

        try {
            $returns = $this->returns->forOrder($store, ['id' => $order['id'], 'legacyResourceId' => (string) $order['legacyResourceId'], 'name' => (string) $order['name']]);
            $data['returns'] = $returns['returns'];
            $data['returns_complete'] = ! $returns['truncated'];
            $data['pages'] += $returns['pages'];
            if ($returns['truncated']) {
                $data['notes'][] = 'Return coverage was truncated.';
            }
        } catch (Throwable) {
            $data['notes'][] = 'Return records could not be read; check the read_returns permission.';
        }

        if (! $includeLedger) {
            return $data;
        }

        $ledger = $this->ledger($store, $order);
        $data['balance'] = $ledger['balance'];
        $data['balance_complete'] = $ledger['complete'];
        $data['payouts'] = $ledger['payouts'];
        $data['notes'] = [...$data['notes'], ...$ledger['notes']];
        $data['pages'] += $ledger['pages'];

        return $data;
    }

    /** @return array{agreements: list<array<string, mixed>>, sales_complete: bool} */
    private function agreements(Store $store, string $orderId): array
    {
        $agreements = [];
        $after = null;
        $pages = 0;
        $complete = true;
        do {
            $response = $this->transport->graphql($store, ShopifyQueries::get('ReconciliationAgreements'), ['id' => $orderId, 'after' => $after]);
            $connection = data_get($response, 'data.order.agreements');
            if (! is_array($connection) || ! is_array($connection['nodes'] ?? null) || ! is_bool($connection['pageInfo']['hasNextPage'] ?? null)) {
                throw new UnexpectedValueException('Shopify returned incomplete sales agreements.');
            }
            foreach ($connection['nodes'] as $agreement) {
                if (! is_array($agreement) || ! is_array($agreement['sales']['nodes'] ?? null)) {
                    throw new UnexpectedValueException('Shopify returned an invalid sales agreement.');
                }
                $complete = $complete && ($agreement['sales']['pageInfo']['hasNextPage'] ?? null) === false;
                $agreements[] = $agreement;
            }
            $hasNext = $connection['pageInfo']['hasNextPage'];
            $next = $connection['pageInfo']['endCursor'] ?? null;
            if ($hasNext && (! is_string($next) || $next === '' || $next === $after)) {
                throw new UnexpectedValueException('Shopify sales pagination did not advance.');
            }
            $after = $next;
            $pages++;
        } while ($hasNext && $pages < self::MAX_PAGES);

        return ['agreements' => $agreements, 'sales_complete' => $complete && ! $hasNext];
    }

    /**
     * Shopify Payments ledger entries of one order. The ledger has no order filter, so it is read for
     * a window around each Shopify Payments transaction and matched by identity.
     *
     * @param  array<string, mixed>  $order
     * @return array{balance: list<array<string, mixed>>, complete: bool, payouts: array<int|string, array<string, mixed>>, notes: list<string>, pages: int}
     */
    private function ledger(Store $store, array $order): array
    {
        $result = ['balance' => [], 'complete' => false, 'payouts' => [], 'notes' => [], 'pages' => 0];
        $windows = $this->windows($order['transactions']);
        if ($windows === []) {
            return [...$result, 'complete' => true];
        }
        $ids = array_map(fn (array $transaction): string => basename((string) ($transaction['id'] ?? '')), $order['transactions']);
        $entries = [];
        $complete = true;
        try {
            foreach ($windows as [$start, $end]) {
                $after = null;
                do {
                    if ($result['pages'] >= self::MAX_PAGES) {
                        $complete = false;
                        break 2;
                    }
                    $response = $this->transport->graphql($store, ShopifyQueries::get('FinancialPayoutTransactions'), ['query' => 'processed_at:>='.$start->toDateString().' processed_at:<'.$end->toDateString(), 'after' => $after]);
                    $connection = data_get($response, 'data.shopifyPaymentsAccount.balanceTransactions');
                    if (! is_array($connection) || ! is_array($connection['nodes'] ?? null) || ! is_bool($connection['pageInfo']['hasNextPage'] ?? null)) {
                        throw new UnexpectedValueException('Shopify Payments is unavailable.');
                    }
                    $result['pages']++;
                    foreach ($connection['nodes'] as $entry) {
                        if (is_array($entry) && is_string($entry['id'] ?? null) && (data_get($entry, 'associatedOrder.id') === $order['id'] || in_array((string) ($entry['sourceOrderTransactionId'] ?? ''), $ids, true))) {
                            $entries[$entry['id']] = $entry;
                        }
                    }
                    $hasNext = $connection['pageInfo']['hasNextPage'];
                    $next = $connection['pageInfo']['endCursor'] ?? null;
                    if ($hasNext && (! is_string($next) || $next === '' || $next === $after)) {
                        throw new UnexpectedValueException('Shopify Payments pagination did not advance.');
                    }
                    $after = $next;
                } while ($hasNext);
            }
        } catch (Throwable) {
            return [...$result, 'notes' => ['Shopify Payments ledger could not be read; fees and payouts are unverified.']];
        }
        $result['balance'] = array_values($entries);
        $result['complete'] = $complete;
        if (! $complete) {
            $result['notes'][] = 'Shopify Payments ledger coverage was truncated; fees and payouts may be missing.';
        }

        foreach ($result['balance'] as $entry) {
            $payoutId = basename((string) data_get($entry, 'associatedPayout.id', ''));
            if (! ctype_digit($payoutId) || isset($result['payouts'][$payoutId])) {
                continue;
            }
            try {
                $result['payouts'][$payoutId] = $this->payouts->payout($store, $payoutId);
                $result['pages']++;
            } catch (Throwable) {
                $result['notes'][] = 'Some payout details could not be read.';
            }
        }
        $result['notes'] = array_values(array_unique($result['notes']));

        return $result;
    }

    /**
     * Merged date windows (end exclusive) around successful Shopify Payments money movements.
     *
     * @param  list<array<string, mixed>>  $transactions
     * @return list<array{CarbonImmutable, CarbonImmutable}>
     */
    private function windows(array $transactions): array
    {
        $windows = [];
        foreach ($transactions as $transaction) {
            $at = $transaction['processedAt'] ?? $transaction['createdAt'] ?? null;
            if (($transaction['gateway'] ?? null) === 'shopify_payments' && ($transaction['status'] ?? null) === 'SUCCESS' && in_array($transaction['kind'] ?? null, ['SALE', 'CAPTURE', 'REFUND'], true) && is_string($at)) {
                $date = CarbonImmutable::parse($at)->utc()->startOfDay();
                $windows[] = [$date->subDay(), $date->addDays(5)];
            }
        }
        usort($windows, fn (array $left, array $right): int => $left[0] <=> $right[0]);
        $merged = [];
        foreach ($windows as [$start, $end]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $start->lte($merged[$last][1])) {
                $merged[$last] = [$merged[$last][0], $end->max($merged[$last][1])];
            } else {
                $merged[] = [$start, $end];
            }
        }

        return $merged;
    }
}
