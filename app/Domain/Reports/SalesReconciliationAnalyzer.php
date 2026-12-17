<?php

namespace App\Domain\Reports;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Builds the sales-to-payments bridge of one order.
 *
 * Sales come only from sales agreements, cash and credit only from order transactions, fees and
 * payouts only from the Shopify Payments ledger, so no amount is counted twice. Every entry keeps
 * its own event date and currency. Nothing is converted, guessed or corrected.
 */
/**
 * @phpstan-type FinancialEntry array{date: string|null, at: string, section: string, category: string, reference: string, currency: string, amount: string|null, detail: string, quantity: int|null, related: string, payout_id: string}
 */
class SalesReconciliationAnalyzer
{
    private const array SALE_LINE_TYPES = ['PRODUCT', 'SHIPPING', 'TIP', 'GIFT_CARD', 'DUTY', 'FEE', 'ADDITIONAL_FEE', 'ADJUSTMENT'];

    private const array NON_CASH_GATEWAYS = ['shopify_store_credit', 'gift_card'];

    private const array BRIDGE_TOTALS = ['goods_sold', 'goods_reversed', 'sales', 'cash_in', 'cash_out', 'credit_in', 'credit_out'];

    private const array SETTLEMENT_TOTALS = ['gross', 'fees', 'net', 'paid_out', 'awaiting_payout'];

    private const string TOLERANCE = '0.01';

    /** @var list<FinancialEntry> */
    private array $entries = [];

    /** @var list<array{code: string, message: string, reference: string}> */
    private array $findings = [];

    /** @var array<string, array<string, BigDecimal>> */
    private array $totals = [];

    /** @var array<string, array<string, BigDecimal>> */
    private array $settlement = [];

    /** @var array<string, list<string>> */
    private array $blocked = [];

    private string $timezone = 'UTC';

    public function __construct(private readonly ExactDecimalAmount $amounts) {}

    /**
     * @param  array<string, mixed>  $data  collected by ShopifyOrderReconciliation
     * @return array{entries: list<FinancialEntry>, summaries: list<array<string, mixed>>, settlement: list<array<string, mixed>>, findings: list<array{code: string, message: string, reference: string}>}
     */
    public function analyze(array $data): array
    {
        $this->entries = $this->findings = $this->totals = $this->settlement = $this->blocked = [];
        $this->timezone = $data['timezone'];

        $this->sales($data);
        $this->payments($data['order']);
        $this->returns($data['returns']);
        $this->ledger($data);
        $summaries = $this->summaries($data);

        $entries = $this->entries;
        usort($entries, fn (array $left, array $right): int => [$left['date'] === null, $left['at']] <=> [$right['date'] === null, $right['at']]);
        $settlement = [];
        foreach ($this->settlement as $currency => $totals) {
            $settlement[] = ['currency' => $currency, ...array_map(strval(...), $totals)];
        }

        return ['entries' => $entries, 'summaries' => $summaries, 'settlement' => $settlement, 'findings' => $this->findings];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function summaries(array $data): array
    {
        $order = $data['order'];
        $presentment = (string) ($order['presentmentCurrencyCode'] ?? '');
        $reported = $this->amounts->money(data_get($order, 'totalOutstandingSet.presentmentMoney'), $presentment);
        $summaries = [];
        foreach ($this->totals as $currency => $totals) {
            $reasons = $this->blocked[$currency] ?? [];
            if (! $data['sales_complete'] || ! $data['transactions_complete']) {
                $reasons[] = 'Sales or payment coverage is incomplete.';
            }
            if (($order['test'] ?? null) !== false) {
                $reasons[] = 'Test orders are not reconciled.';
            }
            if ($currency !== $presentment) {
                $reasons[] = 'Records in a second currency are shown without conversion.';
            }
            $difference = $reasons === [] ? $totals['sales']
                ->minus($totals['cash_in'])->plus($totals['cash_out'])
                ->minus($totals['credit_in'])->plus($totals['credit_out']) : null;
            $outstanding = $currency === $presentment ? $reported : null;
            if ($difference !== null) {
                if ($difference->isGreaterThan(self::TOLERANCE)) {
                    $this->finding('outstanding', 'Net sales exceed money and credit received; payment is outstanding.', $currency.' '.$difference);
                } elseif ($difference->isLessThan('-'.self::TOLERANCE)) {
                    $this->finding('owed_to_customer', 'Money and credit received exceed net sales; a refund or credit may be due.', $currency.' '.$difference->abs());
                }
                if ($outstanding !== null && $outstanding->minus($difference->isPositive() ? $difference : BigDecimal::of('0'))->abs()->isGreaterThan(self::TOLERANCE)) {
                    $this->finding('outstanding_mismatch', 'The bridge difference does not match the outstanding amount reported by Shopify.', $currency.' '.$outstanding);
                }
            }
            $summaries[] = [
                'currency' => $currency,
                ...array_map(strval(...), $totals),
                'difference' => $difference === null ? null : (string) $difference,
                'reported_outstanding' => $outstanding === null ? null : (string) $outstanding,
                'reasons' => array_values(array_unique($reasons)),
            ];
        }

        return $summaries;
    }

    /** @param array<string, mixed> $data */
    private function sales(array $data): void
    {
        foreach ($data['agreements'] as $agreement) {
            foreach ($agreement['sales']['nodes'] as $sale) {
                $currency = (string) data_get($sale, 'totalAmount.presentmentMoney.currencyCode', '');
                $amount = $this->amounts->money(data_get($sale, 'totalAmount.presentmentMoney'), $currency);
                $action = (string) ($sale['actionType'] ?? '');
                $line = (string) ($sale['lineType'] ?? '');
                $supported = $amount !== null && $currency !== ''
                    && in_array($action, ['ORDER', 'RETURN', 'UPDATE'], true) && in_array($line, self::SALE_LINE_TYPES, true)
                    && ! ($line === 'PRODUCT' && $action === 'RETURN' && $amount->isPositive());
                $category = match (true) {
                    ! $supported => 'unsupported_sale',
                    $action === 'RETURN' => 'sale_reversed',
                    $action === 'UPDATE' => 'sale_updated',
                    default => 'sale',
                };
                $this->entry($supported ? 'bridge' : 'unsupported', $category, $agreement['happenedAt'] ?? null, (string) ($sale['id'] ?? ''), $currency, $amount,
                    detail: trim($line.' · '.($agreement['reason'] ?? ''), ' ·'),
                    related: (string) ($agreement['id'] ?? ''),
                    quantity: is_int($sale['quantity'] ?? null) ? $sale['quantity'] : null,
                );
                if (! $supported) {
                    $this->blocked[$currency ?: (string) ($data['order']['presentmentCurrencyCode'] ?? '')][] = 'Unsupported sales records are excluded.';
                    $this->finding('unsupported_sale', 'A sales record of an unsupported kind is shown separately.', (string) ($sale['id'] ?? ''));

                    continue;
                }
                $this->add($currency, 'sales', $amount);
                $this->add($currency, $amount->isNegative() ? 'goods_reversed' : 'goods_sold', $amount);
            }
        }
    }

    /** @param array<string, mixed> $order */
    private function payments(array $order): void
    {
        $returnByTransaction = [];
        foreach ($order['refunds'] as $refund) {
            $linked = data_get($refund, 'transactions.nodes', []);
            foreach ($linked as $transaction) {
                $returnByTransaction[(string) ($transaction['id'] ?? '')] = (string) data_get($refund, 'return.id', '');
            }
            if ($linked !== []) {
                continue;
            }
            $currency = (string) data_get($refund, 'totalRefundedSet.presentmentMoney.currencyCode', '');
            $total = $this->amounts->money(data_get($refund, 'totalRefundedSet.presentmentMoney'), $currency);
            $unexplained = $total === null || ! $total->isZero();
            $this->entry($unexplained ? 'unmatched' : 'info', 'refund_without_transaction', $refund['createdAt'] ?? null, (string) ($refund['id'] ?? ''), $currency, $total, related: (string) data_get($refund, 'return.id', ''));
            if ($unexplained) {
                $this->finding('refund_without_transaction', 'A refund record has an amount but no payment transaction.', (string) ($refund['id'] ?? ''));
            }
        }

        foreach ($order['transactions'] as $transaction) {
            $id = (string) ($transaction['id'] ?? '');
            $kind = (string) ($transaction['kind'] ?? '');
            $status = (string) ($transaction['status'] ?? '');
            $gateway = (string) ($transaction['gateway'] ?? '');
            $currency = (string) data_get($transaction, 'amountSet.presentmentMoney.currencyCode', '');
            $amount = $this->amounts->money(data_get($transaction, 'amountSet.presentmentMoney'), $currency);
            $direction = match ($kind) {
                'SALE', 'CAPTURE' => 'in',
                'REFUND', 'CHANGE' => 'out',
                default => null,
            };

            [$section, $category] = match (true) {
                ($transaction['test'] ?? null) !== false => ['unsupported', 'test_transaction'],
                in_array($status, ['FAILURE', 'ERROR'], true) => ['info', 'failed_transaction'],
                in_array($status, ['PENDING', 'AWAITING_RESPONSE', 'UNKNOWN'], true) => ['pending', 'pending_transaction'],
                $status === 'SUCCESS' && in_array($kind, ['AUTHORIZATION', 'EMV_AUTHORIZATION', 'VOID'], true) => ['info', 'authorization'],
                $status !== 'SUCCESS' || $direction === null || $amount === null || $gateway === '' => ['unsupported', 'unsupported_transaction'],
                $gateway === 'shopify_store_credit' => ['bridge', $direction === 'in' ? 'store_credit_redeemed' : 'store_credit_issued'],
                $gateway === 'gift_card' => ['bridge', $direction === 'in' ? 'gift_card_redeemed' : 'gift_card_refunded'],
                default => ['bridge', $direction === 'in' ? 'payment_received' : 'refund_paid'],
            };
            $this->entry($section, $category, $transaction['processedAt'] ?? $transaction['createdAt'] ?? null, $id, $currency, $amount,
                detail: trim($gateway.' · '.$kind.' · '.$status, ' ·'),
                related: $returnByTransaction[$id] ?? '',
            );

            if ($category === 'pending_transaction') {
                $this->finding('pending_transaction', 'A payment transaction is still pending and is not counted.', $id);
            } elseif ($category === 'unsupported_transaction') {
                $this->blocked[$currency ?: (string) ($order['presentmentCurrencyCode'] ?? '')][] = 'Unsupported payment transactions are excluded.';
                $this->finding('unsupported_transaction', 'A payment transaction of an unsupported kind is shown separately.', $id);
            } elseif ($section === 'bridge' && $direction !== null && $amount !== null) {
                $this->add($currency, (in_array($gateway, self::NON_CASH_GATEWAYS, true) ? 'credit_' : 'cash_').$direction, $amount);
            }
        }
    }

    /**
     * Physical return activity. Units only: the money side is already in sales and payments.
     *
     * @param  list<array<string, mixed>>  $returns
     */
    private function returns(array $returns): void
    {
        foreach ($returns as $return) {
            $id = (string) $return['id'];
            $status = (string) ($return['status'] ?? '');
            $open = ! in_array($status, ['CLOSED', 'CANCELED', 'DECLINED'], true);
            $this->entry($open ? 'pending' : 'info', 'return', $return['createdAt'] ?? null, $id, detail: trim(($return['name'] ?? '').' · '.$status, ' ·'));
            if ($open) {
                $this->finding('open_return', 'A return or exchange is not closed yet.', $id);
            }
            foreach ($return['exchange_lines'] as $line) {
                $unprocessed = (int) ($line['unprocessedQuantity'] ?? 0) > 0 && ! in_array($status, ['CANCELED', 'DECLINED'], true);
                $this->entry($unprocessed ? 'pending' : 'info', 'exchange_item', $return['createdAt'] ?? null, (string) ($line['id'] ?? ''),
                    detail: implode(', ', array_filter(array_map(fn (array $item): string => (string) (($item['sku'] ?? '') ?: ($item['title'] ?? '')), $line['lineItems'] ?? []))),
                    related: $id,
                    quantity: (int) ($line['quantity'] ?? 0),
                );
            }
            foreach ($return['reverse_lines'] as $line) {
                foreach ($line['dispositions'] ?? [] as $disposition) {
                    $this->entry('info', 'physical_disposition', $disposition['createdAt'] ?? null, (string) ($disposition['id'] ?? ''),
                        detail: trim(($disposition['type'] ?? '').' · '.data_get($disposition, 'location.name', ''), ' ·'),
                        related: $id,
                        quantity: (int) ($disposition['quantity'] ?? 0),
                    );
                }
            }
        }
    }

    /**
     * Fees and payouts from the Shopify Payments ledger, in the payout currency.
     *
     * @param  array<string, mixed>  $data
     */
    private function ledger(array $data): void
    {
        $expected = [];
        foreach ($data['order']['transactions'] as $transaction) {
            if (($transaction['status'] ?? null) !== 'SUCCESS' || ($transaction['test'] ?? null) !== false || ! in_array($transaction['kind'] ?? null, ['SALE', 'CAPTURE', 'REFUND'], true)) {
                continue;
            }
            if (($transaction['gateway'] ?? null) === 'shopify_payments') {
                $expected[basename((string) $transaction['id'])] = $transaction;
            } elseif (! in_array($transaction['gateway'] ?? null, self::NON_CASH_GATEWAYS, true)) {
                $this->entry('unmatched', 'settlement_unverified', $transaction['processedAt'] ?? null, (string) $transaction['id'], (string) data_get($transaction, 'amountSet.presentmentMoney.currencyCode', ''), detail: (string) ($transaction['gateway'] ?? ''));
            }
        }

        $matched = [];
        $shares = [];
        foreach ($data['balance'] as $record) {
            $id = (string) $record['id'];
            $type = (string) ($record['type'] ?? '');
            $source = (string) ($record['sourceOrderTransactionId'] ?? '');
            $currency = (string) data_get($record, 'net.currencyCode', '');
            $gross = $this->amounts->money($record['amount'] ?? null, $currency);
            $fee = $this->amounts->money($record['fee'] ?? null, $currency);
            $net = $this->amounts->money($record['net'] ?? null, $currency);
            $at = $record['transactionDate'] ?? null;

            if (($record['test'] ?? null) !== false || ! in_array($type, ['CHARGE', 'REFUND'], true) || $gross === null || $fee === null || $net === null) {
                $this->entry('unsupported', 'unsupported_ledger_entry', $at, $id, $currency, $net, detail: $type, related: $source);
                $this->finding('unsupported_ledger_entry', 'A Shopify Payments entry of an unsupported kind is shown separately.', $id);

                continue;
            }
            $transaction = $expected[$source] ?? null;
            if ($transaction === null || isset($matched[$source]) || ! in_array($transaction['kind'], $type === 'CHARGE' ? ['SALE', 'CAPTURE'] : ['REFUND'], true) || data_get($record, 'associatedOrder.id', $data['order']['id']) !== $data['order']['id']) {
                $this->entry('unmatched', 'unmatched_ledger_entry', $at, $id, $currency, $net, detail: $type, related: $source);
                $this->finding('unmatched_ledger_entry', 'A Shopify Payments entry could not be matched to exactly one order transaction.', $id);

                continue;
            }
            $matched[$source] = true;
            $orderAmount = $this->amounts->money(data_get($transaction, 'amountSet.presentmentMoney'), $currency);
            if ($orderAmount !== null && $gross->abs()->minus($orderAmount->abs())->abs()->isGreaterThan(self::TOLERANCE)) {
                $this->finding('ledger_amount_mismatch', 'The Shopify Payments amount differs from the order transaction amount.', $id);
            }
            $this->entry('settlement', 'ledger_gross', $at, $id, $currency, $gross, detail: $type, related: $source);
            if (! $fee->isZero()) {
                $this->entry('settlement', 'fee', $at, $id, $currency, $fee, detail: $type, related: $source);
            }

            $payoutId = basename((string) data_get($record, 'associatedPayout.id', ''));
            $payout = $data['payouts'][$payoutId] ?? null;
            $paid = ($payout['status'] ?? null) === 'PAID' && data_get($payout, 'net.currencyCode') === $currency;
            foreach (['gross' => $gross, 'fees' => $fee, 'net' => $net, ($paid ? 'paid_out' : 'awaiting_payout') => $net] as $key => $value) {
                $this->settlement[$currency] ??= array_fill_keys(self::SETTLEMENT_TOTALS, BigDecimal::of('0'));
                $this->settlement[$currency][$key] = $this->settlement[$currency][$key]->plus($value);
            }
            $key = ($payout === null ? '' : $payoutId).'|'.$currency;
            $shares[$key] = ($shares[$key] ?? BigDecimal::of('0'))->plus($net);
        }

        foreach ($shares as $key => $share) {
            [$payoutId, $currency] = explode('|', $key);
            $payout = $data['payouts'][$payoutId] ?? null;
            $status = (string) ($payout['status'] ?? '');
            $paid = $status === 'PAID' && data_get($payout, 'net.currencyCode') === $currency;
            $this->entry($paid ? 'settlement' : 'pending', 'payout_share', $payout['issuedAt'] ?? null, $payoutId, $currency, $share, detail: $status, payoutId: $payoutId);
            if (in_array($status, ['FAILED', 'CANCELED'], true)) {
                $this->finding('payout_status', 'Payout is failed or canceled according to Shopify.', $payoutId);
            }
        }

        foreach (array_diff_key($expected, $matched) as $transaction) {
            $this->entry('unmatched', 'missing_ledger_entry', $transaction['processedAt'] ?? null, (string) $transaction['id'], (string) data_get($transaction, 'amountSet.presentmentMoney.currencyCode', ''), detail: (string) $transaction['kind']);
            $this->finding('missing_ledger_entry', 'No Shopify Payments ledger entry was found; fee and payout are unverified.', (string) $transaction['id']);
        }
    }

    private function entry(string $section, string $category, mixed $at, string $reference, string $currency = '', ?BigDecimal $amount = null, string $detail = '', string $related = '', ?int $quantity = null, string $payoutId = ''): void
    {
        $date = null;
        $instant = '';
        if (is_string($at) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T/', $at) === 1) {
            try {
                $parsed = CarbonImmutable::parse($at);
                $date = $parsed->setTimezone($this->timezone)->toDateString();
                $instant = $parsed->utc()->format('Y-m-d\TH:i:s\Z');
            } catch (Throwable) {
                $date = null;
            }
        }
        $this->entries[] = [
            'date' => $date, 'at' => $instant, 'section' => $section, 'category' => $category, 'reference' => $reference,
            'currency' => $currency, 'amount' => $amount === null ? null : (string) $amount,
            'detail' => $detail, 'quantity' => $quantity, 'related' => $related, 'payout_id' => $payoutId,
        ];
    }

    private function add(string $currency, string $key, BigDecimal $amount): void
    {
        $this->totals[$currency] ??= array_fill_keys(self::BRIDGE_TOTALS, BigDecimal::of('0'));
        $this->totals[$currency][$key] = $this->totals[$currency][$key]->plus($amount);
    }

    private function finding(string $code, string $message, string $reference): void
    {
        $this->findings[] = compact('code', 'message', 'reference');
    }
}
