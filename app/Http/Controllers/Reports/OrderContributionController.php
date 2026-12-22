<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\QueuedReportRunner;
use App\Application\Reports\ReportResult;
use App\Application\Reports\RunOrderContributionReport;
use App\Http\Requests\OrderContributionRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class OrderContributionController extends ReportController
{
    public function create(): View
    {
        return view('reports.order-contribution', $this->viewData());
    }

    public function store(OrderContributionRequest $request, QueuedReportRunner $reports): View|RedirectResponse
    {
        $store = $this->resolveStore($request);
        [$start, $end] = $this->dateRange($request);
        $after = $request->validated('after');
        $configurationError = $store->missingShopifyCredentials();

        return $this->runQueued($reports, $request, $store, $configurationError, 'order_contribution', RunOrderContributionReport::class, [$start, $end, $after], $start, $end, fn (?ReportResult $result, bool $failed) => view('reports.order-contribution', $this->viewData($start, $end, $result, $failed, $configurationError)));
    }

    /** @param ReportResult<array<string, mixed>>|null $result
     * @return array<string, mixed> */
    private function viewData(?string $start = null, ?string $end = null, ?ReportResult $result = null, bool $reportFailed = false, bool $configurationError = false): array
    {
        return [...$this->dateRangeViewData($start, $end), 'result' => $result, 'reportFailed' => $reportFailed, 'configurationError' => $configurationError];
    }
}
