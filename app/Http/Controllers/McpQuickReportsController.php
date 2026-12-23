<?php

namespace App\Http\Controllers;

use App\Application\Reports\CompareKlaviyoWeeks;
use App\Application\Reports\CompareLocalOperationsPeriods;
use App\Application\Reports\FindBillingDiscrepancies;
use App\Application\Reports\FindCatalogMarketDifferences;
use App\Application\Reports\FindCatalogSaleIssues;
use App\Application\Reports\FindDelayedRefreshes;
use App\Application\Reports\FindDuplicateShipmentCharges;
use App\Application\Reports\FindExpensiveShipments;
use App\Application\Reports\FindKlaviyoFlowsNeedingReview;
use App\Application\Reports\FindOrdersNeedingAttention;
use App\Application\Reports\FindPackageEvidenceGaps;
use App\Application\Reports\FindPackedAwaitingHandoff;
use App\Application\Reports\FindPostPushChanges;
use App\Application\Reports\FindRefundsWithoutReceipt;
use App\Application\Reports\FindStalledShipments;
use App\Application\Reports\FindVoidedLabelsWithoutCredit;
use App\Application\Reports\ListCatalogChanges;
use App\Application\Reports\ListLocalOrders;
use App\Application\Reports\LoadOperationsBriefing;
use App\Application\Reports\MeasureCarrierServiceDelays;
use App\Application\Reports\ReconcileReturnReceipts;
use App\Integrations\Mcp\ArchiveRefreshState;
use App\Integrations\Mcp\ArchiveRefreshStatusTool;
use Illuminate\Http\Request;
use Illuminate\View\View;

class McpQuickReportsController extends Controller
{
    public function __invoke(
        Request $request,
        LoadOperationsBriefing $briefing,
        FindPackageEvidenceGaps $packageEvidence,
        ListLocalOrders $orders,
        CompareLocalOperationsPeriods $trends,
        CompareKlaviyoWeeks $klaviyoWeeks,
        FindStalledShipments $stalled,
        FindBillingDiscrepancies $billing,
        ListCatalogChanges $catalog,
        FindOrdersNeedingAttention $orderAttention,
        ReconcileReturnReceipts $returns,
        FindDelayedRefreshes $delays,
        FindDuplicateShipmentCharges $duplicates,
        FindVoidedLabelsWithoutCredit $voidCredits,
        FindPostPushChanges $postPush,
        MeasureCarrierServiceDelays $carrierDelays,
        FindCatalogMarketDifferences $catalogMarkets,
        FindPackedAwaitingHandoff $handoff,
        FindExpensiveShipments $expensive,
        FindRefundsWithoutReceipt $refunds,
        FindKlaviyoFlowsNeedingReview $flows,
        FindCatalogSaleIssues $saleIssues,
        ArchiveRefreshStatusTool $refresh,
        ArchiveRefreshState $states,
        ?string $report = null,
    ): View {
        $store = $this->resolveStore($request);
        $operator = $this->authenticatedUser($request);
        $today = today($store->shopTimezone());
        $archiveProfiles = fn (): array => $refresh->profiles($states, $store, $operator->id, includeAttempts: false);
        $result = match ($report) {
            'briefing' => $briefing->handle($store, $operator, $archiveProfiles()),
            'package-evidence' => $packageEvidence->handle($store, $today->copy()->subDays(6), $today, beforeId: $this->packageCursor($request)),
            'recent-orders' => $orders->handle($store, ['page' => $this->reportPage($request)]),
            'weekly-trends' => $trends->handle(
                $store, $operator,
                $today->copy()->subDays(7), $today->copy()->subDay(),
                $today->copy()->subDays(14), $today->copy()->subDays(8),
            ),
            'klaviyo-weekly' => $klaviyoWeeks->handle($store, $operator),
            'stalled-shipments' => $stalled->handle($store, $this->reportPage($request)),
            'billing-discrepancies' => $billing->handle($store, $this->reportPage($request)),
            'catalog-changes' => $catalog->handle($store, $operator, $this->reportPage($request)),
            'orders-needing-attention' => $orderAttention->handle($store, $this->reportPage($request)),
            'return-reconciliation' => $returns->handle($store, $this->reportPage($request)),
            'delayed-refreshes' => $delays->handle($store, $archiveProfiles()),
            'duplicate-shipment-charges' => $duplicates->handle($store, $this->reportPage($request)),
            'voided-labels-without-credit' => $voidCredits->handle($store, $this->reportPage($request)),
            'post-push-changes' => $postPush->handle($store, $this->reportPage($request)),
            'carrier-service-delays' => $carrierDelays->handle($store),
            'klaviyo-report-gaps' => $klaviyoWeeks->coverage($store, $operator),
            'catalog-market-differences' => $catalogMarkets->handle($store, $operator, $this->reportPage($request)),
            'packed-awaiting-handoff' => $handoff->handle($store, $this->reportPage($request)),
            'expensive-shipments' => $expensive->handle($store),
            'refunds-without-receipt' => $refunds->handle($store, $this->reportPage($request)),
            'klaviyo-flows-needing-review' => $flows->handle($store, $operator),
            'catalog-sale-issues' => $saleIssues->handle($store, $operator, $this->reportPage($request)),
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
