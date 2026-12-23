<?php

namespace App\Application\Reports;

use App\Application\Notifications\ReportNotifier;
use App\Application\Operations\SyncAuditIssues;
use App\Application\Orders\FilterStoreShipStationOrders;
use App\Domain\Reports\AuditOrderAnalyzer;
use App\Domain\Reports\DuplicateOrderClusterer;
use App\Integrations\ShipStation\ShipStationClientFactory;
use App\Integrations\Shopify\Contracts\ShopifyOrders;
use App\Models\Store;
use Carbon\CarbonImmutable;
use LogicException;
use Throwable;

class RunAudit
{
    public function __construct(private readonly ShipStationClientFactory $factory, private readonly ShopifyOrders $shopify, private readonly AuditOrderAnalyzer $analyzer, private readonly RecordRun $runs, private readonly SyncAuditIssues $issues, private readonly ReportNotifier $notifier, private readonly FilterStoreShipStationOrders $storeOrders, private readonly DuplicateOrderClusterer $clusterer = new DuplicateOrderClusterer) {}

    /** @return ReportResult<array<string, mixed>> */
    public function handle(Store $store, string $start, string $end): ReportResult
    {
        $started = microtime(true);

        try {
            $client = $this->factory->forStore($store) ?? throw new LogicException('ShipStation credentials are required.');
            $shopify = $this->shopify->itemMismatchCandidates($store, $start, $end);
            $onHold = $this->shopify->onHoldFulfillmentCandidates($store, $start, $end);
            $shipstation = $this->storeOrders->handle($store, $client->fetchAllOrders($start, CarbonImmutable::parse($end)->addDays(7)->toDateString()));
            $ignored = [];
            foreach ($store->ignoredOrders()->get() as $row) {
                $ignored[$row->order_number] = ['reason' => $row->reason, 'ignored_at' => (string) $row->ignored_at];
            }
            $onHoldIds = [];
            foreach ($onHold['fulfillment_orders'] as $fulfillmentOrder) {
                $orderId = $fulfillmentOrder['order']['legacyResourceId'] ?? null;
                if (is_scalar($orderId)) {
                    $onHoldIds[(string) $orderId] = true;
                }
            }
            $result = $this->analyzer->analyze($shopify['orders'], $shipstation, $ignored, $onHoldIds);
            $this->issues->handle($store, $result['missing'], $shopify['truncated'] || $onHold['truncated'] ? [] : $result['found']);
            $store->auditSnapshots()->updateOrCreate(['tool' => 'run_audit', 'report_date' => $store->shopToday()], ['start_date' => $start, 'end_date' => $end, 'rows_found' => count($result['missing']), 'result' => ['missing' => $result['missing'], 'found' => count($result['found']), 'skipped' => count($result['skipped']), 'ignored' => count($result['ignored']), 'shopify_total' => count($shopify['orders']), 'shipstation_total' => count($shipstation), 'truncated' => $shopify['truncated'] || $onHold['truncated']]]);
            $this->runs->handle($store, ['tool' => 'run_audit', 'status' => $result['missing'] ? 'issues_found' : 'ok', 'start_date' => $start, 'end_date' => $end, 'duration_seconds' => round(microtime(true) - $started, 3), 'scanned' => count($shopify['orders']), 'rows_found' => count($result['missing']), 'meta' => ['shipstation_total' => count($shipstation), 'found' => count($result['found']), 'skipped' => count($result['skipped']), 'ignored' => count($result['ignored'])], 'attachment' => ['headers' => ['Order', 'Placed', 'Email', 'Total'], 'rows' => array_map(fn (array $order): array => [(string) ($order['name'] ?? $order['order_number'] ?? ''), (string) ($order['created_at'] ?? ''), (string) ($order['email'] ?? ''), (string) ($order['total_price'] ?? '')], $result['missing'])]]);
            $this->notifier->auditFinished(
                $store,
                "{$start} → {$end}",
                array_map(fn (array $order): array => ['name' => (string) ($order['name'] ?? $order['order_number'] ?? ''), 'total' => (float) ($order['total_price'] ?? 0)], $result['missing']),
                ['found' => count($result['found']), 'skipped' => count($result['skipped']), 'ignored' => count($result['ignored']), 'shipstation_total' => count($shipstation)],
                round(microtime(true) - $started, 3),
            );

            return new ReportResult(rows: $result['missing'], scanned: count($shopify['orders']), pages: 0, truncated: $shopify['truncated'] || $onHold['truncated'], params: ['startDate' => $start, 'endDate' => $end], meta: ['found' => count($result['found']), 'skipped' => count($result['skipped']), 'ignored' => count($result['ignored']), 'shopifyTotal' => count($shopify['orders']), 'shipstationTotal' => count($shipstation), 'shopifyTruncated' => $shopify['truncated'] || $onHold['truncated'], 'duplicates' => $this->clusterer->cluster($shopify['orders'])]);
        } catch (Throwable $exception) {
            $this->runs->handle($store, ['tool' => 'run_audit', 'status' => 'error', 'start_date' => $start, 'end_date' => $end, 'duration_seconds' => round(microtime(true) - $started, 3), 'error' => 'Audit failed.']);
            throw $exception;
        }
    }
}
