@extends('layouts.app')

@section('content')
    <div class="flex flex-col gap-6">
        <x-page-header :title="__('Operations results')" :subtitle="__('Recorded case completions, recurring problems and received claim payments.')"><x-button variant="ghost" :href="route('operational-issues.index')">{{ __('Issue triage') }}</x-button></x-page-header>
        <x-card><form class="flex flex-wrap items-end gap-4" method="GET">
            @foreach (['start_date' => ['From', $start], 'end_date' => ['To', $end]] as $field => [$label, $value])<label>{{ __($label) }}<input class="mt-2 block rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" type="date" name="{{ $field }}" value="{{ $value }}" required></label>@endforeach
            <x-button type="submit">{{ __('Filter') }}</x-button>
        </form></x-card>
        @if ($errors->any())<x-alert tone="error">{{ $errors->first() }}</x-alert>@endif
        <x-alert>{{ __('Case history is measured only from recorded events; older resolutions are not reconstructed.') }} {{ __('History since') }}: {{ $historySince ?? '—' }} UTC. {{ __('Dates use the store timezone.') }}</x-alert>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <x-stat-tile label="Recorded completions" :value="$resolvedCount"><x-slot:sub>{{ __('Distinct cases') }}: {{ $resolvedIssues }}</x-slot:sub></x-stat-tile>
            <x-stat-tile label="Average resolution hours" :value="$averageHours ?? '—'" />
            <x-stat-tile label="Reopened cases" :value="$reopenedCount" />
            <x-stat-tile label="Active cases now" :value="$openCount" />
        </div>
        <x-data-table :headers="['Source tool', 'Recorded completions', 'Reopened cases', 'Average resolution hours']">
            @forelse ($sources as $source)<tr><td class="px-4 py-3">{{ $source->source_tool }}</td><td class="px-4 py-3">{{ $source->resolved_count }}</td><td class="px-4 py-3">{{ $source->reopened_count }}</td><td class="px-4 py-3">{{ $source->average_seconds === null ? '—' : round($source->average_seconds / 3600, 1) }}</td></tr>@empty<tr><td class="p-6" colspan="4"><x-empty-state :title="__('No case completions in this period.')" /></td></tr>@endforelse
        </x-data-table>
        <x-card><h2 class="text-lg font-semibold">{{ __('Received claim payments') }}</h2><p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ __('Recorded payments by receipt date and currency. Requested and approved amounts are excluded.') }}</p>
            <dl class="mt-4 flex flex-wrap gap-6">@forelse ($recovered as $currency => $amount)<div><dt class="text-sm">{{ $currency }}</dt><dd class="text-xl font-semibold">{{ $amount }}</dd></div>@empty<div>{{ __('No received payments in this period.') }}</div>@endforelse</dl>
        </x-card>
    </div>
@endsection
