<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\QueuedReportRunner;
use App\Application\Reports\ReportResult;
use App\Application\Reports\RunAudit;
use App\Enums\ReportRunStatus;
use App\Http\Requests\DateRangeReportRequest;
use App\Jobs\RunQueuedReport;
use App\Models\Store;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use Throwable;

class RunAuditController extends ReportController
{
    public function create(): View
    {
        return view('reports.run-audit', $this->viewData());
    }

    public function store(DateRangeReportRequest $request, RunAudit $audit): View
    {
        [$store, $start, $end] = $this->context($request);
        $configurationError = $this->configurationError($store);
        $result = null;
        $reportFailed = false;
        if (! $configurationError) {
            try {
                $result = $audit->handle($store, $start, $end);
            } catch (Throwable $exception) {
                $reportFailed = true;
                $this->logFailure('Run audit failed.', $exception, $store);
            }
        }

        return view('reports.run-audit', $this->viewData($start, $end, $result, $reportFailed, $configurationError));
    }

    public function queue(DateRangeReportRequest $request, QueuedReportRunner $reports): RedirectResponse
    {
        [$store, $start, $end] = $this->context($request);
        if ($this->configurationError($store)) {
            return back()->withErrors(['queue' => __('reports.integration_credentials_required')]);
        }
        $run = $reports->createAuditRun($store, $start, $end, $request->user()?->getAuthIdentifier());
        if ($run === null) {
            return back()->with('status', __('reports.audit_already_queued'));
        }
        try {
            $run->forceFill(['parameters' => $request->validated()])->save();
            RunQueuedReport::dispatch($run->getKey());
        } catch (Throwable $exception) {
            $store->reportRuns()->whereKey($run->getKey())->where('status', ReportRunStatus::Queued)->update(['status' => ReportRunStatus::Failed, 'finished_at' => now()]);
            throw $exception;
        }
        activity('operator-actions')->causedBy($request->user())->performedOn($store)
            ->withProperties(['start_date' => $start, 'end_date' => $end])->log('queue_audit');

        return back()->with('status', __('reports.audit_queued'));
    }

    /** @return array{Store,string,string} */
    private function context(DateRangeReportRequest $request): array
    {
        return [$this->resolveStore($request), (string) $request->validated('start_date'), (string) $request->validated('end_date')];
    }

    private function configurationError(Store $store): bool
    {
        return $store->missingShopifyCredentials() || $store->missingShipStationCredentials();
    }

    /**
     * @param  ReportResult<array<string, mixed>>|null  $result
     * @return array<string,mixed>
     */
    private function viewData(?string $start = null, ?string $end = null, ?ReportResult $result = null, bool $reportFailed = false, bool $configurationError = false): array
    {
        return compact('result', 'reportFailed', 'configurationError') + $this->dateRangeViewData($start, $end);
    }
}
