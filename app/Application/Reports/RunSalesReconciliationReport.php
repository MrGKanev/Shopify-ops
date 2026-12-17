<?php

namespace App\Application\Reports;

use App\Domain\Reports\SalesReconciliationAnalyzer;
use App\Integrations\Shopify\ShopifyOrderReconciliation;
use App\Models\Store;
use Carbon\CarbonImmutable;

class RunSalesReconciliationReport
{
    public function __construct(private readonly ShopifyOrderReconciliation $shopify, private readonly SalesReconciliationAnalyzer $analyzer) {}

    /** @return ReportResult<array{code: string, message: string, reference: string}> */
    public function handle(Store $store, string $orderNumber): ReportResult
    {
        $data = $this->shopify->collect($store, $orderNumber);
        $params = ['order_number' => $orderNumber];
        if ($data['order'] === null) {
            return new ReportResult(rows: [], scanned: 0, pages: $data['pages'], params: $params, meta: ['found' => false]);
        }
        $analysis = $this->analyzer->analyze($data);

        return new ReportResult(
            rows: $analysis['findings'], scanned: 1, pages: $data['pages'],
            truncated: ! ($data['sales_complete'] && $data['transactions_complete'] && $data['returns_complete'] && $data['balance_complete']),
            params: $params,
            meta: [
                'found' => true,
                'shop' => $store->shopify_store,
                'order' => ['name' => (string) $data['order']['name'], 'id' => (string) $data['order']['legacyResourceId']],
                'entries' => $analysis['entries'], 'summaries' => $analysis['summaries'], 'settlement' => $analysis['settlement'],
                'notes' => $data['notes'], 'timezone' => $data['timezone'], 'checkedAt' => CarbonImmutable::now($data['timezone'])->toIso8601String(),
            ],
        );
    }
}
