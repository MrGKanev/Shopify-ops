<?php

namespace App\Http\Controllers;

use App\Models\ReportRun;
use App\Models\RunLog;
use App\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class JobQueueController extends Controller
{
    public function index(Request $request): View
    {
        $usingRedis = config('queue.default') === 'redis';
        $canManageQueue = Gate::allows('manage-administration');
        $jobs = $usingRedis || ! $canManageQueue ? null : DB::table('jobs')->latest('id')->paginate(100, ['*'], 'jobs');
        $failed = $canManageQueue ? DB::table('failed_jobs')->latest('id')->paginate(100, ['*'], 'failed') : null;
        $store = $request->attributes->get('activeStore');
        $auditRuns = $store->reportRuns()->where('tool', 'run_audit')->latest('id')->limit(100)
            ->get(['id', 'store_id', 'status', 'start_date', 'end_date', 'failure_reason', 'created_at', 'finished_at']);
        $rowsFoundByRange = $this->auditRowsFoundByRange($store, $auditRuns);
        $auditRuns->each(function (ReportRun $auditRun) use ($rowsFoundByRange): void {
            $auditRun->setAttribute('rows_found', $rowsFoundByRange[$auditRun->start_date?->toDateString().'|'.$auditRun->end_date?->toDateString()] ?? null);
        });

        $remediationGroups = $store->remediationRuns()->select('group_uuid')->groupBy('group_uuid')->orderByRaw('MAX(id) DESC')->limit(10)->pluck('group_uuid');

        return view('jobs.index', [
            'auditRuns' => $auditRuns,
            'remediationGroups' => $store->remediationRuns()->whereIn('group_uuid', $remediationGroups)->latest('id')->get(['id', 'group_uuid', 'action', 'status'])->groupBy('group_uuid'),
            'jobs' => $jobs,
            'failed' => $failed,
            'usingRedis' => $usingRedis,
            'canManageQueue' => $canManageQueue,
            'canViewHorizon' => Gate::allows('viewHorizon'),
        ]);
    }

    /**
     * Rows found by the latest run_audit log for each start|end date range shown in the audit run list.
     *
     * @param  Collection<int, ReportRun>  $auditRuns
     * @return array<string, int>
     */
    private function auditRowsFoundByRange(Store $store, Collection $auditRuns): array
    {
        $starts = $auditRuns->map(fn (ReportRun $run): ?string => $run->start_date?->toDateString())->filter();
        $ends = $auditRuns->map(fn (ReportRun $run): ?string => $run->end_date?->toDateString())->filter();
        if ($starts->isEmpty() || $ends->isEmpty()) {
            return [];
        }
        $rowsFound = [];
        $store->runLogs()->where('tool', 'run_audit')
            ->where('start_date', '>=', $starts->min())->where('start_date', '<', CarbonImmutable::parse($starts->max())->addDay()->toDateString())
            ->where('end_date', '>=', $ends->min())->where('end_date', '<', CarbonImmutable::parse($ends->max())->addDay()->toDateString())
            ->orderBy('id')
            ->get(['id', 'start_date', 'end_date', 'rows_found'])
            ->each(function (RunLog $run) use (&$rowsFound): void {
                $rowsFound[$run->start_date?->toDateString().'|'.$run->end_date?->toDateString()] = (int) $run->rows_found;
            });

        return $rowsFound;
    }

    public function retry(string $uuid): RedirectResponse
    {
        abort_unless(DB::table('failed_jobs')->where('uuid', $uuid)->exists(), 404);
        Artisan::call('queue:retry', ['id' => [$uuid]]);

        return back()->with('status', __('Failed job queued for retry.'));
    }

    public function destroy(string $uuid): RedirectResponse
    {
        abort_unless(DB::table('failed_jobs')->where('uuid', $uuid)->exists(), 404);
        Artisan::call('queue:forget', ['id' => $uuid]);

        return back()->with('status', __('Failed job removed.'));
    }
}
