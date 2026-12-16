<?php

namespace App\Http\Controllers;

use App\Application\Reports\CompareLocalKlaviyoPeriods;
use App\Application\Reports\LocalOperationsOverview;
use App\Application\Reports\LocalOperationsRollups;
use App\Application\Reports\ReconcilePackageWeights;
use App\Integrations\Mcp\ArchiveRefreshState;
use App\Integrations\Mcp\ArchiveRefreshStatusTool;
use App\Integrations\Mcp\LocalOperationsOverviewTool;
use App\Integrations\Mcp\LocalOperationsTrendsTool;
use App\Integrations\Mcp\LocalOrdersTool;
use App\Integrations\Mcp\OperationsBriefingTool;
use App\Integrations\Mcp\PackageEvidenceQueueTool;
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
        ?string $report = null,
    ): View {
        $store = $this->resolveStore($request);
        $operator = $this->authenticatedUser($request);
        $today = today($store->shopTimezone());
        $result = match ($report) {
            'briefing' => $briefing->report($store, $operator, $overviewTool, $overview, $refresh, $states),
            'package-evidence' => $queue->report($weights, $store, $today->copy()->subDays(6), $today, beforeId: $this->packageCursor($request)),
            'recent-orders' => $orders->report($store, ['page' => $this->orderPage($request)]),
            'weekly-trends' => $trends->report(
                $rollups, $klaviyo, $store, $operator,
                $today->copy()->subDays(7), $today->copy()->subDay(),
                $today->copy()->subDays(14), $today->copy()->subDays(8),
            ),
            'archive-refresh' => ['profiles' => $refresh->profiles($states, $store, $operator->id)],
            null => null,
            default => abort(404),
        };

        return view('mcp.quick-reports', compact('store', 'report', 'result'));
    }

    private function orderPage(Request $request): int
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
