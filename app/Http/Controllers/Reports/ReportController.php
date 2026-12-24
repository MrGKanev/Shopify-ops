<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\QueuedReportRunner;
use App\Application\Reports\ReportResult;
use App\Enums\ReportRunStatus;
use App\Http\Controllers\Controller;
use App\Integrations\Exceptions\IntegrationException;
use App\Models\ReportRun;
use App\Models\Store;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;

abstract class ReportController extends Controller
{
    /** Days covered by a report form before the operator picks a range. */
    protected const int DEFAULT_RANGE_DAYS = 30;

    /**
     * Runs (or reuses) a queued report and hands the outcome to $view; skips the run when credentials are missing.
     *
     * @param  class-string  $report
     * @param  list<mixed>  $arguments
     * @param  Closure(ReportResult<array<string, mixed>>|null, bool, ReportRun|null): View  $view
     */
    protected function runQueued(QueuedReportRunner $reports, Request $request, Store $store, bool $configurationError, string $tool, string $report, array $arguments, ?string $startDate, ?string $endDate, Closure $view): View|RedirectResponse
    {
        if ($configurationError) {
            return $view(null, false, null);
        }
        $run = $reports->run($request, $store, $tool, $report, $arguments, $startDate, $endDate);
        if ($run->status === ReportRunStatus::Completed && config('reports.tools.'.$tool.'.schedule_action') === $report && ! $run->result()?->truncated) {
            request()->attributes->set('scheduleSourceRun', $run);
        }
        if ($reports->shouldRedirect($request, $run)) {
            return $reports->redirectToResult($request);
        }

        return $view($run->result(), $run->hasFailed(), $run);
    }

    /**
     * The validated start_date and end_date of a date-range report request.
     *
     * @return array{string, string}
     */
    protected function dateRange(FormRequest $request): array
    {
        return [(string) $request->validated('start_date'), (string) $request->validated('end_date')];
    }

    /**
     * View data for a report's date-range fields, defaulting to the last $defaultDays days.
     *
     * @return array{startDate: string, endDate: string}
     */
    protected function dateRangeViewData(?string $startDate = null, ?string $endDate = null, int $defaultDays = self::DEFAULT_RANGE_DAYS): array
    {
        return [
            'startDate' => $startDate ?? now()->subDays($defaultDays)->toDateString(),
            'endDate' => $endDate ?? now()->toDateString(),
        ];
    }

    /**
     * The result to export as CSV: the completed run for these arguments when one exists, otherwise a fresh scan.
     * A failed scan is logged and turned into a redirect back with an export error.
     *
     * @param  class-string  $report
     * @param  list<mixed>  $arguments
     * @param  Closure(): ReportResult<array<string, mixed>>  $scan
     * @return ReportResult<array<string, mixed>>|RedirectResponse
     */
    protected function exportResult(QueuedReportRunner $reports, Store $store, string $tool, string $report, array $arguments, Closure $scan, string $failureMessage): ReportResult|RedirectResponse
    {
        try {
            return $reports->completedResult($store, $tool, $report, $arguments) ?? $scan();
        } catch (Throwable $exception) {
            $this->logFailure($failureMessage, $exception, $store);

            return back()->withErrors(['export' => __('reports.export_failed')]);
        }
    }

    protected function logFailure(string $message, Throwable $exception, Store $store): void
    {
        Log::warning($message, ['exception_type' => $exception::class, 'status' => $exception instanceof IntegrationException ? $exception->status : ($exception instanceof RequestException ? $exception->response->status() : null), 'store_id' => $store->getKey()]);
    }
}
