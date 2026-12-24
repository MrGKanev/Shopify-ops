<?php

namespace App\Application\Reports;

use App\Enums\ReportRunStatus;
use App\Jobs\RunQueuedReport;
use App\Models\ReportRun;
use App\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Runs reports on the queue instead of inside the web request.
 *
 * Submitting the report form (POST) queues a new run and redirects to the report's result URL,
 * which carries the same parameters as a query string. Loading that URL (GET) finds the run by
 * its parameters and shows its result, or a "still running" page that refreshes itself. With a
 * synchronous queue (tests, local setups without a worker) the run finishes before the redirect
 * would happen, so the result is rendered straight away.
 */
class QueuedReportRunner
{
    /** How long an identical run that is still queued or running is reused instead of starting another. */
    private const int PENDING_REUSE_MINUTES = 15;

    /** How long a finished run stays reachable from its result URL. */
    private const int RESULT_LIFETIME_HOURS = 24;

    /**
     * @param  class-string  $report  an action whose handle(Store $store, ...$arguments) returns the result
     * @param  list<mixed>  $arguments  JSON-serializable arguments passed after the store
     */
    public function run(
        Request $request,
        Store $store,
        string $tool,
        string $report,
        array $arguments,
        ?string $startDate = null,
        ?string $endDate = null,
    ): ReportRun {
        $hash = $this->hash($tool, $report, $arguments);
        $selectedRun = $request->isMethod('GET') ? $request->query('report_run') : null;
        if ($selectedRun !== null) {
            $selectedId = filter_var($selectedRun, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            abort_if($selectedId === false, 404);

            return $store->reportRuns()->where('tool', $tool)->where('report', $report)->where('status', ReportRunStatus::Completed)->whereKey($selectedId)->firstOrFail();
        }
        $run = $request->isMethod('GET')
            ? $this->latest($store, $tool, $hash, now()->subHours(self::RESULT_LIFETIME_HOURS))
            : $this->latest($store, $tool, $hash, now()->subMinutes(self::PENDING_REUSE_MINUTES), pendingOnly: true);

        if ($run === null) {
            abort_if($request->isMethod('GET'), 404);
            $run = $this->createRun($store, $tool, $report, $arguments, $startDate, $endDate, $request->user()?->getAuthIdentifier());
            $run->forceFill(['parameters' => $request instanceof FormRequest ? $request->validated() : []])->save();
            RunQueuedReport::dispatch($run->getKey());
            $run->refresh();
        }

        if ($run->hasFailed() && $run->failure_reason !== null) {
            request()->attributes->set('reportFailureReason', $run->failure_reason);
        }

        if ($run->isPending()) {
            request()->attributes->set('pendingReportRun', $run);
        }

        return $run;
    }

    /** @param class-string $report
     * @param list<mixed> $arguments */
    public function createRun(Store $store, string $tool, string $report, array $arguments, ?string $startDate, ?string $endDate, int|string|null $userId = null): ReportRun
    {
        try {
            return Cache::lock('report-dispatch:'.$store->getKey(), 10)->block(3, fn (): ReportRun => $this->createLockedRun($store, $tool, $report, $arguments, $startDate, $endDate, $userId));
        } catch (LockTimeoutException) {
            abort(429);
        }
    }

    public function createAuditRun(Store $store, string $startDate, string $endDate, int|string|null $userId): ?ReportRun
    {
        try {
            return Cache::lock('report-dispatch:'.$store->getKey(), 10)->block(3, function () use ($store, $startDate, $endDate, $userId): ?ReportRun {
                $pending = $store->reportRuns()->where('tool', 'run_audit')->where('start_date', '>=', $startDate)->where('start_date', '<', CarbonImmutable::parse($startDate)->addDay()->toDateString())
                    ->where('end_date', '>=', $endDate)->where('end_date', '<', CarbonImmutable::parse($endDate)->addDay()->toDateString())->whereIn('status', ReportRunStatus::pending())->exists();
                if ($pending) {
                    return null;
                }

                return $this->createLockedRun($store, 'run_audit', RunAudit::class, [$startDate, $endDate], $startDate, $endDate, $userId);
            });
        } catch (LockTimeoutException) {
            abort(429);
        }
    }

    /** @param class-string $report
     * @param list<mixed> $arguments */
    private function createLockedRun(Store $store, string $tool, string $report, array $arguments, ?string $startDate, ?string $endDate, int|string|null $userId): ReportRun
    {
        abort_if($store->reportRuns()->whereIn('status', ReportRunStatus::pending())->count() >= max(1, (int) config('security.report_pending_limit', 10)), 429);
        abort_if($store->reportRuns()->where('created_at', '>=', now('UTC')->startOfDay())->count() >= max(1, (int) config('security.report_daily_limit', 500)), 429);

        return $store->reportRuns()->create([
            'user_id' => $userId, 'tool' => $tool, 'report' => $report, 'arguments' => $arguments,
            'arguments_hash' => $this->hash($tool, $report, $arguments), 'start_date' => $startDate, 'end_date' => $endDate, 'status' => ReportRunStatus::Queued,
        ]);
    }

    /**
     * Whether the controller should redirect to the result URL instead of rendering: only after
     * a form submission whose run has not finished yet.
     */
    public function shouldRedirect(Request $request, ReportRun $run): bool
    {
        return $run->isPending() && ! $request->isMethod('GET');
    }

    /**
     * The result URL for the submitted report: its ".result" route with the validated parameters.
     */
    public function redirectToResult(Request $request): RedirectResponse
    {
        $routeName = (string) $request->route()?->getName();
        $resultRoute = preg_replace('/\.store$/', '.result', $routeName) ?? $routeName;

        return redirect()->route($resultRoute, $request->except(['_token', '_method']));
    }

    /**
     * The result of a finished run with the same parameters, so an export does not scan the APIs again.
     *
     * @param  class-string  $report
     * @param  list<mixed>  $arguments

     * @return ReportResult<array<string, mixed>>|null */
    public function completedResult(Store $store, string $tool, string $report, array $arguments): ?ReportResult
    {
        if (($selectedRun = request()->input('report_run')) !== null) {
            $selectedId = filter_var($selectedRun, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            abort_if($selectedId === false, 404);

            return $store->reportRuns()->where('tool', $tool)->where('report', $report)->where('status', ReportRunStatus::Completed)->whereKey($selectedId)->firstOrFail()->result();
        }
        $run = $this->latest($store, $tool, $this->hash($tool, $report, $arguments), now()->subHours(self::RESULT_LIFETIME_HOURS));

        return $run?->result();
    }

    private function latest(Store $store, string $tool, string $hash, mixed $since, bool $pendingOnly = false): ?ReportRun
    {
        return $store->reportRuns()
            ->where('tool', $tool)
            ->where('arguments_hash', $hash)
            ->where('created_at', '>=', $since)
            ->when($pendingOnly, fn ($query) => $query->whereIn('status', ReportRunStatus::pending()))
            ->latest('id')
            ->first();
    }

    /** @param  list<mixed>  $arguments */
    private function hash(string $tool, string $report, array $arguments): string
    {
        return hash('sha256', (string) json_encode([$tool, $report, $arguments]));
    }
}
