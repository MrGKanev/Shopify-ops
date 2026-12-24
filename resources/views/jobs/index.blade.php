@extends('layouts.app')

@section('content')
    <div class="flex flex-col gap-6">
        <x-page-header eyebrow="Operations" title="{{ __('Job Queue') }}" subtitle="Monitor background work, audit executions, and failed jobs for the active store.">
            @if ($usingRedis && $canViewHorizon)
                <x-button size="sm" variant="ghost" :href="route('horizon.index')">{{ __('Open Horizon') }}</x-button>
            @endif
        </x-page-header>

        <x-card>
            <h2 class="text-xl font-bold">{{ __('Order remediation') }}</h2>
            <x-data-table class="mt-4" :headers="['Action', 'Progress', 'Result']">
                @forelse ($remediationGroups as $group => $runs)
                    @php($finished = $runs->whereIn('status', ['completed', 'failed', 'blocked', 'cancelled'])->count())
                    <tr>
                        <td class="px-4 py-3">{{ __(\App\Application\Orders\BuildRemediationPlan::ACTIONS[$runs->first()->action] ?? $runs->first()->action) }}</td>
                        <td class="px-4 py-3"><label class="flex flex-col gap-1">{{ $finished }} / {{ $runs->count() }} {{ __('finished') }}<progress max="{{ $runs->count() }}" value="{{ $finished }}" class="h-2 w-48"></progress></label></td>
                        <td class="px-4 py-3"><x-button size="sm" variant="ghost" :href="route('orders.remediation.show', $group)">{{ __('View changes and results') }}</x-button></td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400">{{ __('No recent remediation jobs.') }}</td></tr>
                @endforelse
            </x-data-table>
        </x-card>

        <x-card>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div><h2 class="text-xl font-bold">{{ __('Audit executions') }}</h2><p class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ __('Queued and completed core audits for this store.') }}</p></div>
                <x-badge tone="info">{{ $auditRuns->count() }} {{ __('recent') }}</x-badge>
            </div>
            <x-data-table class="mt-4" :headers="['Range', 'Status', 'Queued', 'Finished', 'Result']">
                @forelse ($auditRuns as $auditRun)
                    <tr>
                        <td class="px-4 py-3 tabular-nums">{{ \App\Support\UiFormat::date($auditRun->start_date) }} → {{ \App\Support\UiFormat::date($auditRun->end_date) }}</td>
                        <td class="px-4 py-3"><x-badge :tone="match ($auditRun->status) { \App\Enums\ReportRunStatus::Completed => 'ok', \App\Enums\ReportRunStatus::Failed => 'danger', default => 'warn' }">{{ ucfirst($auditRun->status->value) }}</x-badge></td>
                        <td class="px-4 py-3 tabular-nums">{{ \App\Support\UiFormat::date($auditRun->created_at, true) }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ $auditRun->finished_at?->toDateTimeString() ?? '—' }}</td>
                        <td class="px-4 py-3">
                            @if ($auditRun->status === \App\Enums\ReportRunStatus::Completed)
                                {{ $auditRun->rows_found ?? '—' }} {{ __('missing') }}
                            @elseif ($auditRun->hasFailed())
                                {{ $auditRun->failure_reason ?? '—' }}
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td class="px-4 py-8 text-center text-slate-500 dark:text-slate-400" colspan="5">{{ __('No audit executions yet.') }}</td></tr>
                @endforelse
            </x-data-table>
        </x-card>

        @if ($canManageQueue)
        @if ($usingRedis)
            <x-card>
                <div class="flex flex-wrap items-center justify-between gap-4">
                    <div><h2 class="text-xl font-bold">{{ __('Pending jobs') }}</h2><p class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ __('Redis queues are monitored in Horizon.') }}</p></div>
                    @if ($canViewHorizon)
                        <x-button size="sm" :href="route('horizon.index')">{{ __('View pending jobs') }}</x-button>
                    @else
                        <div class="text-right"><x-badge tone="info">{{ __('Admins only') }}</x-badge><p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ __('Pending job details are only visible to administrators in the Horizon dashboard.') }}</p></div>
                    @endif
                </div>
            </x-card>
        @else
            <x-card>
                <div class="flex flex-wrap items-center justify-between gap-3"><div><h2 class="text-xl font-bold">{{ __('Pending jobs') }}</h2><p class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ __('Waiting in the') }} {{ config('queue.default') }} {{ __('queue.') }}</p></div><x-badge tone="info">{{ __('Pending ·') }} {{ $jobs->total() }}</x-badge></div>
                <x-data-table class="mt-4" :headers="['ID', 'Queue', 'Job', 'Attempts', 'Available']">
                    @forelse ($jobs as $job)
                        @php($payload = json_decode($job->payload, true) ?: [])
                        <tr><td class="px-4 py-3 tabular-nums">{{ $job->id }}</td><td class="px-4 py-3">{{ $job->queue }}</td><td class="max-w-md truncate px-4 py-3">{{ $payload['displayName'] ?? $payload['job'] ?? __('Unknown job') }}</td><td class="px-4 py-3 tabular-nums">{{ $job->attempts }}</td><td class="px-4 py-3 tabular-nums">{{ date('Y-m-d H:i:s', $job->available_at) }}</td></tr>
                    @empty
                        <tr><td class="px-4 py-8 text-center text-slate-500 dark:text-slate-400" colspan="5">{{ __('No pending jobs.') }}</td></tr>
                    @endforelse
                </x-data-table>
                {{ $jobs->links() }}
            </x-card>
        @endif

        <x-card>
            <div class="flex flex-wrap items-center justify-between gap-3"><div><h2 class="text-xl font-bold">{{ __('Failed jobs') }}</h2><p class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ __('Retry a recoverable job or remove obsolete failures.') }}</p></div><x-badge :tone="$failed->total() > 0 ? 'danger' : 'ok'">{{ __('Failed ·') }} {{ $failed->total() }}</x-badge></div>
            <x-data-table class="mt-4" :headers="['Job', 'Queue', 'Failed', 'Actions']">
                @forelse ($failed as $job)
                    @php($payload = json_decode($job->payload, true) ?: [])
                    <tr><td class="max-w-md truncate px-4 py-3">{{ $payload['displayName'] ?? $payload['job'] ?? __('Unknown job') }}<div class="mt-1 font-mono text-xs text-slate-500 dark:text-slate-400">{{ $job->uuid }}</div></td><td class="px-4 py-3">{{ $job->queue }}</td><td class="px-4 py-3 tabular-nums">{{ $job->failed_at }}</td><td class="px-4 py-3"><div class="flex gap-2"><form method="POST" action="{{ route('jobs.retry', $job->uuid) }}">@csrf <x-button size="sm" type="submit">{{ __('Retry') }}</x-button></form><form method="POST" action="{{ route('jobs.destroy', $job->uuid) }}" data-confirm="{{ __('Forget this failed job? It cannot be retried afterwards.') }}">@csrf @method('DELETE') <x-button size="sm" variant="danger" type="submit">{{ __('Forget') }}</x-button></form></div></td></tr>
                @empty
                    <tr><td class="px-4 py-8 text-center text-slate-500 dark:text-slate-400" colspan="4">{{ __('No failed jobs.') }}</td></tr>
                @endforelse
            </x-data-table>
            {{ $failed->links() }}
        </x-card>
        @endif
    </div>
@endsection
