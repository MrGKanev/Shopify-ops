<?php

namespace App\Application\Reports;

use App\Domain\Reports\SalesReconciliationAnalyzer;
use App\Integrations\Shopify\ShopifyOrderReconciliation;
use App\Integrations\Shopify\ShopifyPayouts;
use App\Models\Store;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Throwable;

class RunSalesReconciliationPeriodReport
{
    public function __construct(
        private readonly ShopifyOrderReconciliation $orders,
        private readonly ShopifyPayouts $payments,
        private readonly SalesReconciliationAnalyzer $analyzer,
    ) {}

    /** @return ReportResult<array{date: string, source: string, event: string, order: string, reference: string, amount: string, currency: string}> */
    public function handle(Store $store, string $startDate, string $endDate): ReportResult
    {
        $rows = $totals = $notes = [];
        $pages = $scanned = 0;
        $partial = false;
        $timezone = $store->shopTimezone();
        try {
            $candidates = $this->orders->periodCandidates($store, CarbonImmutable::parse($startDate, $timezone));
            $pages++;
            if ($candidates['timezone'] !== $timezone) {
                $timezone = $candidates['timezone'];
                $candidates = $this->orders->periodCandidates($store, CarbonImmutable::parse($startDate, $timezone));
                $pages++;
            }
            if ($candidates['truncated']) {
                $partial = true;
                $notes[] = 'The order candidate scan reached its 10-order limit.';
            }
            foreach ($candidates['orders'] as $id) {
                try {
                    $data = $this->orders->historicalOrder($store, $id, $timezone);
                    $pages += $data['pages'];
                    $scanned++;
                    if (! $data['sales_complete'] || ! $data['transactions_complete'] || ! $data['returns_complete']) {
                        $partial = true;
                        $notes[] = 'Some order sources returned incomplete data.';
                    }
                    foreach ($this->analyzer->analyze($data)['entries'] as $entry) {
                        if ($entry['section'] !== 'bridge' || $entry['amount'] === null || $entry['date'] === null || $entry['date'] < $startDate || $entry['date'] > $endDate) {
                            continue;
                        }
                        $rows[] = [
                            'date' => $entry['date'], 'source' => 'order', 'event' => $entry['category'],
                            'order' => (string) ($data['order']['name'] ?? ''), 'reference' => $entry['reference'],
                            'amount' => $entry['amount'], 'currency' => $entry['currency'],
                        ];
                    }
                } catch (Throwable) {
                    $partial = true;
                    $notes[] = 'Some candidate orders could not be reconciled.';
                }
            }
        } catch (Throwable) {
            $partial = true;
            $notes[] = 'The Shopify order candidate search was unavailable.';
        }

        $start = CarbonImmutable::parse($startDate, $timezone);
        $end = CarbonImmutable::parse($endDate, $timezone)->addDay();
        foreach (['balance' => false, 'payout' => true] as $source => $payouts) {
            try {
                $records = $this->payments->periodEvents($store, $start, $end, $payouts);
                $pages += $records['pages'];
                $partial = $partial || ! $records['complete'];
                if (! $records['complete']) {
                    $notes[] = $payouts ? 'Shopify Payments payout coverage was truncated.' : 'Shopify Payments balance coverage was truncated.';
                }
                foreach ($records['nodes'] as $record) {
                    if (($record['test'] ?? false) === true) {
                        continue;
                    }
                    $timestamp = $record[$payouts ? 'issuedAt' : 'transactionDate'] ?? null;
                    if (! is_string($timestamp) || preg_match('/\\A[0-9]{4}-[0-9]{2}-[0-9]{2}T/', $timestamp) !== 1) {
                        $partial = true;
                        $notes[] = 'Some Shopify Payments records had no usable event date.';

                        continue;
                    }
                    $date = CarbonImmutable::parse($timestamp)->setTimezone($timezone)->toDateString();
                    if ($date < $startDate || $date > $endDate) {
                        continue;
                    }
                    foreach ($payouts ? ['net'] : ['amount', 'fee', 'net'] as $field) {
                        $amount = $record[$field]['amount'] ?? null;
                        $currency = $record[$field]['currencyCode'] ?? null;
                        if (! is_string($amount) || preg_match('/\\A-?[0-9]+(?:\\.[0-9]+)?\\z/', $amount) !== 1 || ! is_string($currency) || preg_match('/\\A[A-Z]{3}\\z/', $currency) !== 1) {
                            $partial = true;
                            $notes[] = 'Some Shopify Payments amounts or currencies could not be confirmed.';

                            continue;
                        }
                        $rows[] = [
                            'date' => $date, 'source' => $source,
                            'event' => (string) ($record[$payouts ? 'status' : 'type'] ?? 'unknown').' · '.$field,
                            'order' => (string) data_get($record, 'associatedOrder.name', ''),
                            'reference' => (string) $record['id'], 'amount' => $amount, 'currency' => $currency,
                        ];
                    }
                }
            } catch (Throwable) {
                $partial = true;
                $notes[] = $payouts ? 'Shopify Payments payouts could not be read completely.' : 'Shopify Payments balance events could not be read completely.';
            }
        }

        foreach ($rows as $row) {
            $key = $row['source'].'|'.$row['event'].'|'.$row['currency'];
            $totals[$key] ??= ['source' => $row['source'], 'event' => $row['event'], 'currency' => $row['currency'], 'amount' => '0'];
            $totals[$key]['amount'] = (string) BigDecimal::of($totals[$key]['amount'])->plus($row['amount']);
        }
        usort($rows, fn (array $left, array $right): int => [$left['date'], $left['source'], $left['reference'], $left['event']] <=> [$right['date'], $right['source'], $right['reference'], $right['event']]);
        ksort($totals);

        return new ReportResult(rows: $rows, scanned: $scanned, pages: $pages, truncated: $partial, meta: [
            'timezone' => $timezone, 'notes' => array_values(array_unique($notes)), 'totals' => array_values($totals),
        ]);
    }
}
