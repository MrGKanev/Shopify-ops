@extends('layouts.app')

@section('content')
    <div class="flex flex-col gap-6">
        <x-page-header eyebrow="Administration" title="{{ __('Backups') }}" subtitle="{{ __('Backups are created on a schedule. Download a copy off the server for extra protection.') }}" />

        <x-card><form class="flex flex-wrap items-end gap-3" method="POST" action="{{ route('admin.backups.store') }}">@csrf <div class="flex flex-col gap-2"><label class="text-sm font-medium" for="scope">{{ __('Backup type') }}</label><select class="rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" id="scope" name="scope"><option value="database">{{ __('Database only') }}</option><option value="full">{{ __('Database and files') }}</option></select></div><x-button type="submit">{{ __('Create backup') }}</x-button></form>@error('backup')<p class="mt-3 text-sm text-red-600 dark:text-red-400">{{ __($message) }}</p>@enderror</x-card>

        @error('verification')<x-alert tone="error">{{ __($message) }}</x-alert>@enderror
        @error('restore')<x-alert tone="error">{{ __($message) }}</x-alert>@enderror
        @error('confirmation')<x-alert tone="error">{{ __($message) }}</x-alert>@enderror

        @if (session('status'))<x-alert tone="ok">{{ session('status') }}</x-alert>@endif

        @if ($operations->isNotEmpty())
            <x-card>
                <h2 class="font-semibold">{{ __('Recent restore operations') }}</h2>
                <div class="mt-3 flex flex-col gap-2">
                    @php($stepLabels = ['verify' => __('backup check'), 'safety_backup' => __('safety backup'), 'maintenance_on' => __('maintenance mode'), 'database' => __('database restore'), 'files' => __('file restore'), 'maintenance_off' => __('leaving maintenance mode')])
                    @foreach ($operations as $operation)
                        @php($filesProgress = $operation['checkpoints']['files_restored'] ?? null)
                        <div class="flex flex-col gap-2 text-sm">
                            <div>
                                <span class="font-mono">{{ basename($operation['path']) }}</span>
                                <x-badge :tone="$operation['status'] === 'completed' ? 'ok' : ($operation['status'] === 'failed' ? 'danger' : 'warn')">{{ ['queued' => __('Waiting'), 'running' => __('In progress'), 'completed' => __('Done'), 'failed' => __('Failed')][$operation['status']] ?? $operation['status'] }}</x-badge>
                                @if ($operation['status'] === 'running' && ! empty($operation['current_step']))<span class="text-slate-500 dark:text-slate-400">{{ __('Step: :step', ['step' => $stepLabels[$operation['current_step']] ?? $operation['current_step']]) }}</span>@endif
                                @if (is_array($filesProgress))<span class="text-slate-500 dark:text-slate-400">{{ __('Files: :restored/:total', ['restored' => $filesProgress['restored'], 'total' => $filesProgress['total']]) }}</span>@endif
                                @if (! empty($operation['safety_backup']))<span class="text-slate-500 dark:text-slate-400">{{ __('Safety backup: :name', ['name' => basename($operation['safety_backup'])]) }}</span>@endif
                            </div>
                            @if ($operation['status'] === 'failed')
                                <x-alert tone="error"><span>@if (! empty($operation['failed_step'])){{ __('Stopped at step “:step”:', ['step' => $stepLabels[$operation['failed_step']] ?? $operation['failed_step']]) }} @endif{{ filled($operation['error'] ?? null) ? \App\Support\UiFormat::text((string) $operation['error']) : '' }}@if (! empty($operation['maintenance_required'])) {{ __('The application may still be in maintenance mode.') }}@endif</span></x-alert>
                            @endif
                            @if ($operation['resumable'])
                                <form class="flex flex-wrap items-center gap-2" method="POST" action="{{ route('admin.backups.restore.resume') }}" data-confirm="{{ __('The restore continues from the last completed step. The safety backup is not created again. Continue?') }}">@csrf<input type="hidden" name="operation" value="{{ $operation['id'] }}"><label class="sr-only" for="resume-confirm-{{ $loop->index }}">{{ __('Type the backup name to confirm') }}</label><input class="w-40 rounded-lg border border-slate-300 px-2 py-1 text-xs dark:border-slate-700 dark:bg-slate-950" id="resume-confirm-{{ $loop->index }}" name="confirmation" placeholder="{{ __('Backup name') }}" required><x-button type="submit" size="sm" variant="danger">{{ __('Resume restore') }}</x-button></form>
                            @endif
                        </div>
                    @endforeach
                </div>
            </x-card>
        @endif

        <x-data-table :headers="['File', 'Size', 'Created', 'Restore check', '']">
            @forelse ($backups as $backup)
                @php($verification = $latestVerifications->get($backup['path']))
                <tr>
                    <td class="px-4 py-3 font-mono">{{ $backup['name'] }}</td>
                    <td class="px-4 py-3">{{ \Illuminate\Support\Number::fileSize($backup['size']) }}</td>
                    <td class="px-4 py-3">{{ $backup['lastModified']->toDayDateTimeString() }}</td>
                    <td class="px-4 py-3">@if ($verification)<x-badge :tone="$verification->status === 'verified' ? 'ok' : 'danger'">{{ __($verification->status === 'verified' ? 'Verified' : 'Failed') }}</x-badge><div class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ \App\Support\UiFormat::relative($verification->verified_at) }} · {{ $verification->duration_ms }} {{ __('ms') }}</div>@else<span class="text-sm text-slate-500 dark:text-slate-400">{{ __('Not checked') }}</span>@endif</td>
                    <td class="px-4 py-3"><div class="flex flex-wrap justify-end gap-2"><form method="POST" action="{{ route('admin.backups.verify') }}">@csrf<input type="hidden" name="path" value="{{ $backup['path'] }}"><x-button type="submit" size="sm" variant="ghost">{{ __('Verify restore') }}</x-button></form>@if ($verification?->status === 'verified')<form class="flex flex-wrap items-center justify-end gap-2" method="POST" action="{{ route('admin.backups.restore') }}" data-confirm="{{ __('This replaces the database and the files with the same name from the backup. Other files are kept. A safety backup is made first. Continue?') }}">@csrf<input type="hidden" name="path" value="{{ $backup['path'] }}"><label class="sr-only" for="restore-confirm-{{ $loop->index }}">{{ __('Type the backup name to confirm') }}</label><input class="w-40 rounded-lg border border-slate-300 px-2 py-1 text-xs dark:border-slate-700 dark:bg-slate-950" id="restore-confirm-{{ $loop->index }}" name="confirmation" placeholder="{{ __('Backup name') }}" required><x-button type="submit" size="sm" variant="danger">{{ __('Restore backup') }}</x-button></form>@endif<x-button :href="route('admin.backups.download', $backup['path'])" size="sm">{{ __('Download') }}</x-button></div></td>
                </tr>
            @empty
                <tr><td class="px-4 py-8 text-center text-slate-500 dark:text-slate-400" colspan="5">{{ __('No backups found.') }}</td></tr>
            @endforelse
        </x-data-table>
    </div>
@endsection
