<?php

namespace App\Http\Controllers;

use App\Application\Reports\CompareLocalKlaviyoPeriods;
use App\Application\Reports\LocalOperationsOverview;
use App\Application\Reports\LocalOperationsRollups;
use App\Application\Reports\ReconcilePackageWeights;
use App\Integrations\Mcp\ArchiveRefreshState;
use App\Integrations\Mcp\ArchiveRefreshStatusTool;
use App\Integrations\Mcp\BillingDiscrepanciesTool;
use App\Integrations\Mcp\CatalogChangesTool;
use App\Integrations\Mcp\KlaviyoWeeklyTool;
use App\Integrations\Mcp\LocalOperationsOverviewTool;
use App\Integrations\Mcp\LocalOperationsTrendsTool;
use App\Integrations\Mcp\LocalOrdersTool;
use App\Integrations\Mcp\OperationsBriefingTool;
use App\Integrations\Mcp\PackageEvidenceQueueTool;
use App\Integrations\Mcp\StalledShipmentsTool;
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
