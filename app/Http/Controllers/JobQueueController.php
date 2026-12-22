<?php

namespace App\Http\Controllers;

use App\Models\ReportRun;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        $rowsFoundByRange = $store->runLogs()->where('tool', 'run_audit')->get()->keyBy(fn ($run): string => $run->start_date->toDateString().'|'.$run->end_date->toDateString())->map(fn ($run): int => (int) $run->rows_found);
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
