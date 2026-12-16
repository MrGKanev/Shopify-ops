<?php

namespace App\Http\Controllers;

use App\Application\Reports\CompareLocalKlaviyoPeriods;
use App\Application\Reports\LocalOperationsOverview;
use App\Application\Reports\LocalOperationsRollups;
use App\Application\Reports\ReconcilePackageWeights;
use App\Integrations\Mcp\ArchiveRefreshState;
use App\Integrations\Mcp\ArchiveRefreshStatusTool;
use App\Integrations\Mcp\BillingDiscrepanciesTool;
use App\Integrations\Mcp\CarrierServiceDelaysTool;
use App\Integrations\Mcp\CatalogChangesTool;
use App\Integrations\Mcp\CatalogMarketDifferencesTool;
use App\Integrations\Mcp\CatalogSaleIssuesTool;
use App\Integrations\Mcp\DelayedRefreshesTool;
use App\Integrations\Mcp\DuplicateShipmentChargesTool;
use App\Integrations\Mcp\ExpensiveShipmentsTool;
use App\Integrations\Mcp\KlaviyoFlowsNeedingReviewTool;
use App\Integrations\Mcp\KlaviyoReportGapsTool;
use App\Integrations\Mcp\KlaviyoWeeklyTool;
use App\Integrations\Mcp\LocalOperationsOverviewTool;
use App\Integrations\Mcp\LocalOperationsTrendsTool;
use App\Integrations\Mcp\LocalOrdersTool;
use App\Integrations\Mcp\OperationsBriefingTool;
use App\Integrations\Mcp\OrdersNeedingAttentionTool;
use App\Integrations\Mcp\PackageEvidenceQueueTool;
use App\Integrations\Mcp\PackedAwaitingHandoffTool;
use App\Integrations\Mcp\PostPushChangesTool;
use App\Integrations\Mcp\RefundsWithoutReceiptTool;
use App\Integrations\Mcp\ReturnReconciliationTool;
use App\Integrations\Mcp\StalledShipmentsTool;
use App\Integrations\Mcp\VoidedLabelsWithoutCreditTool;
use Illuminate\Http\Request;
use Illuminate\View\View;

class McpQuickReportsController extends Controller
{
    public function __invoke(
        Request $request,
        OperationsBriefingTool $briefing,
        LocalOperationsOverviewTool $overviewTool,
        LocalOperationsOverview $overview,
        PackageEvidenceQueueTool $queue,
        ReconcilePackageWeights $weights,
        ArchiveRefreshStatusTool $refresh,
        ArchiveRefreshState $states,
        LocalOrdersTool $orders,
        LocalOperationsTrendsTool $trends,
        LocalOperationsRollups $rollups,
        CompareLocalKlaviyoPeriods $klaviyo,
        KlaviyoWeeklyTool $klaviyoWeekly,
        StalledShipmentsTool $stalled,
        BillingDiscrepanciesTool $billing,
        CatalogChangesTool $catalog,
        OrdersNeedingAttentionTool $orderAttention,
        ReturnReconciliationTool $returns,
        DelayedRefreshesTool $delays,
        DuplicateShipmentChargesTool $duplicates,
        VoidedLabelsWithoutCreditTool $voidCredits,
        PostPushChangesTool $postPush,
        CarrierServiceDelaysTool $carrierDelays,
        KlaviyoReportGapsTool $klaviyoGaps,
        CatalogMarketDifferencesTool $catalogMarkets,
        PackedAwaitingHandoffTool $handoff,
        ExpensiveShipmentsTool $expensive,
        RefundsWithoutReceiptTool $refunds,
        KlaviyoFlowsNeedingReviewTool $flows,
        CatalogSaleIssuesTool $saleIssues,
        ?string $report = null,
    ): View {
        $store = $this->resolveStore($request);
        $operator = $this->authenticatedUser($request);
        $today = today($store->shopTimezone());
        $result = match ($report) {
            'briefing' => $briefing->report($store, $operator, $overviewTool, $overview, $refresh, $states),
            'package-evidence' => $queue->report($weights, $store, $today->copy()->subDays(6), $today, beforeId: $this->packageCursor($request)),
            'recent-orders' => $orders->report($store, ['page' => $this->reportPage($request)]),
            'weekly-trends' => $trends->report(
                $rollups, $klaviyo, $store, $operator,
                $today->copy()->subDays(7), $today->copy()->subDay(),
                $today->copy()->subDays(14), $today->copy()->subDays(8),
            ),
            'klaviyo-weekly' => $klaviyoWeekly->report($store, $operator),
            'stalled-shipments' => $stalled->report($store, $this->reportPage($request)),
            'billing-discrepancies' => $billing->report($store, $this->reportPage($request)),
            'catalog-changes' => $catalog->report($store, $operator, $this->reportPage($request)),
            'orders-needing-attention' => $orderAttention->report($store, $this->reportPage($request)),
            'return-reconciliation' => $returns->report($store, $this->reportPage($request)),
            'delayed-refreshes' => $delays->report($store, $operator),
            'duplicate-shipment-charges' => $duplicates->report($store, $this->reportPage($request)),
            'voided-labels-without-credit' => $voidCredits->report($store, $this->reportPage($request)),
            'post-push-changes' => $postPush->report($store, $this->reportPage($request)),
            'carrier-service-delays' => $carrierDelays->report($store),
            'klaviyo-report-gaps' => $klaviyoGaps->report($store, $operator),
            'catalog-market-differences' => $catalogMarkets->report($store, $operator, $this->reportPage($request)),
            'packed-awaiting-handoff' => $handoff->report($store, $this->reportPage($request)),
            'expensive-shipments' => $expensive->report($store),
            'refunds-without-receipt' => $refunds->report($store, $this->reportPage($request)),
            'klaviyo-flows-needing-review' => $flows->report($store, $operator),
            'catalog-sale-issues' => $saleIssues->report($store, $operator, $this->reportPage($request)),
            'archive-refresh' => ['profiles' => $refresh->profiles($states, $store, $operator->id)],
            null => null,
            default => abort(404),
        };

        return view('mcp.quick-reports', compact('store', 'report', 'result'));
    }

    private function reportPage(Request $request): int
    {
        $input = $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:10000']]);

        return (int) ($input['page'] ?? 1);
    }

    private function packageCursor(Request $request): ?int
    {
        $input = $request->validate(['before_id' => ['nullable', 'integer', 'min:1']]);

        return isset($input['before_id']) ? (int) $input['before_id'] : null;
    }
}
