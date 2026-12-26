@extends('layouts.app')

@section('content')
    <div class="flex flex-col gap-6">
        <x-page-header eyebrow="Operations" title="{{ __('Issue triage') }}" :subtitle="__(':count open or in-progress issues for :store', ['count' => $openCount, 'store' => $activeStore->label])">
            <x-button size="sm" variant="ghost" :href="route('operations.review')">{{ __('Operations results') }}</x-button>
            @can('manage-administration')<x-button size="sm" variant="ghost" :href="route('admin.issue-workflows.index')">{{ __('Workflow rules') }}</x-button>@endcan
            <x-button size="sm" variant="ghost" :href="route('orders.remediation.create')">{{ __('Fix orders') }}</x-button>
            <x-button size="sm" variant="ghost" :href="route('operational-issues.import-freshness')">{{ __('Import freshness') }}</x-button>
            <x-button size="sm" :href="route('reports.run-audit')">{{ __('Run audit') }}</x-button>
        </x-page-header>

        @if ($errors->any())<x-alert tone="error">{{ $errors->first() }}</x-alert>@endif
        @if ($alerts->isNotEmpty())
            <x-card><h2 class="font-semibold">{{ __('Your notifications') }}</h2><ul class="mt-3 flex flex-col gap-3">
                @foreach ($alerts as $alert)<li class="flex flex-wrap items-center justify-between gap-3"><a class="font-medium text-indigo-600 underline dark:text-indigo-400" href="{{ route('operational-issues.show', $alert->data['issue_id']) }}">{{ __($alert->data['reason']) }} · {{ $alert->data['title'] }}</a><form method="POST" action="{{ route('operational-issues.alerts.read', $alert->id) }}">@csrf<x-button size="sm" type="submit" variant="ghost">{{ __('Mark read') }}</x-button></form></li>@endforeach
            </ul></x-card>
        @endif
        <div class="flex flex-wrap gap-2">
            @foreach (['' => 'All', 'open' => 'Open', 'in_progress' => 'In progress', 'resolved' => 'Resolved', 'ignored' => 'Ignored'] as $value => $label)
                @php($filters = array_filter(['status' => $value ?: null, 'mine' => $mine ? 1 : null, 'overdue' => $overdue ? 1 : null, 'source' => $source ?: null]))
                <a class="rounded-lg px-3 py-1.5 text-sm font-medium {{ $status === $value ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300' }}" href="{{ route('operational-issues.index', $filters) }}" @if ($status === $value) aria-current="page" @endif>{{ __($label) }}</a>
            @endforeach
            @foreach (['mine' => ['My issues', $mine], 'overdue' => ['Overdue', $overdue]] as $filter => [$label, $active])
                @php($filters = array_filter(['status' => $status ?: null, 'mine' => $filter === 'mine' ? ($active ? null : 1) : ($mine ? 1 : null), 'overdue' => $filter === 'overdue' ? ($active ? null : 1) : ($overdue ? 1 : null), 'source' => $source ?: null]))
                <a class="rounded-lg px-3 py-1.5 text-sm font-medium {{ $active ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300' }}" href="{{ route('operational-issues.index', $filters) }}" @if ($active) aria-pressed="true" @endif>{{ __($label) }}</a>
            @endforeach
            @if ($source === 'delivery_watch') <a class="rounded-lg bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white" aria-current="true" href="{{ route('operational-issues.index', array_filter(['status' => $status ?: null, 'mine' => $mine ? 1 : null, 'overdue' => $overdue ? 1 : null])) }}">{{ __('Delivery exceptions') }}</a> @else <a class="rounded-lg bg-slate-100 px-3 py-1.5 text-sm font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300" href="{{ route('operational-issues.index', array_filter(['status' => $status ?: null, 'mine' => $mine ? 1 : null, 'overdue' => $overdue ? 1 : null, 'source' => 'delivery_watch'])) }}">{{ __('Delivery exceptions') }}</a> @endif
        </div>

        <x-data-table :headers="['Issue', 'Priority', 'Owner', 'Due', 'Seen', 'Status', 'Action']">
            @forelse ($issues as $issue)
                <tr id="issue-{{ $issue->id }}">
                    <td class="px-4 py-3"><a class="font-semibold text-indigo-600 underline dark:text-indigo-400" href="{{ route('operational-issues.show', $issue) }}">{{ \App\Support\UiFormat::text($issue->title) }}</a><div class="text-xs text-slate-500 dark:text-slate-400">{{ $issue->source_tool }} · {{ trans_choice('{1} :count occurrence|[2,*] :count occurrences', $issue->occurrences) }}</div>@if ($issue->reference && in_array($issue->source_tool, ['run_audit', 'shopify_webhook'], true))<a class="mt-1 inline-flex text-xs font-medium text-indigo-600 dark:text-indigo-400" href="{{ route('orders.timeline', ['order_number' => $issue->reference]) }}">{{ __('Open order timeline ·') }} {{ $issue->reference }}</a>@elseif (data_get($issue->payload, 'order_number'))<a class="mt-1 inline-flex text-xs font-medium text-indigo-600 dark:text-indigo-400" href="{{ route('orders.timeline', ['order_number' => data_get($issue->payload, 'order_number')]) }}">{{ __('Open order timeline ·') }} {{ data_get($issue->payload, 'order_number') }}</a>@endif
                        @if ($issue->source_tool === 'return_exceptions')
                            <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">{{ __(data_get($issue->payload, 'next_action', '')) }} · {{ \App\Support\UiFormat::date(data_get($issue->payload, 'due_at'), true) }}</p>
                            <x-button class="mt-2" size="sm" variant="ghost" :href="route('reports.return-rma.result', ['start_date' => data_get($issue->payload, 'start_date'), 'end_date' => data_get($issue->payload, 'end_date')]).'#return-'.basename($issue->reference).'-'.data_get($issue->payload, 'kind')">{{ __('Open return exception') }}</x-button>
                        @elseif ($issue->source_tool === 'shipment_movement')
                            <x-badge tone="warn">{{ __(data_get($issue->payload, 'classification', 'movement_unknown')) }}</x-badge>
                            <p class="mt-1 text-xs">{{ __('Tracking') }}: {{ data_get($issue->payload, 'tracking_number') }} · {{ data_get($issue->payload, 'carrier') }}</p>
                            <p class="text-xs">{{ __('Last carrier progress') }}: {{ data_get($issue->payload, 'last_progress_at') ?? '—' }}</p>
                            <p class="text-xs">{{ __('Set the due date from the actual carrier claim policy. No deadline is inferred automatically.') }}</p>
                        @elseif ($issue->source_tool === 'order_changed_after_push')
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ __('Verify the items and shipping details in ShipStation before fulfillment.') }}</p>
                            @if (data_get($issue->payload, 'diff'))
                                <details class="mt-2 text-xs"><summary class="cursor-pointer">{{ __('Show shipping differences') }}</summary>
                                    @foreach ($issue->payload['diff'] as $field => $difference)
                                        <p class="mt-1 break-all">{{ $field }} · Shopify: {{ is_array($difference['shopify']) ? json_encode($difference['shopify'], JSON_UNESCAPED_UNICODE) : $difference['shopify'] }} · ShipStation: {{ is_array($difference['shipstation']) ? json_encode($difference['shipstation'], JSON_UNESCAPED_UNICODE) : $difference['shipstation'] }}</p>
                                    @endforeach
                                </details>
                            @endif
                            @if ($issue->status->isActive() && in_array(data_get($issue->payload, 'shipstation_status'), ['awaiting_shipment', 'awaiting_payment', 'on_hold'], true))
                                <x-button class="mt-2" size="sm" :href="route('orders.remediation.create', ['order_number' => data_get($issue->payload, 'order_number'), 'action' => 'sync_shipstation'])">{{ __('Review ShipStation update') }}</x-button>
                            @endif
                        @elseif ($issue->source_tool === 'shipstation_sync')
                            <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">{{ __('Shipment') }} #{{ data_get($issue->payload, 'shipment_id') }} · {{ __('Tracking') }}: {{ data_get($issue->payload, 'tracking_number') ?: '—' }}</p>
                            <ul class="mt-2 list-disc pl-4 text-xs text-slate-500 dark:text-slate-400">
                                @foreach (data_get($issue->payload, 'findings', []) as $finding)
                                    <li>{{ __($finding) }}</li>
                                @endforeach
                            </ul>
                        @elseif ($issue->source_tool === 'repeated_shipping_address')
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ __('Warning only: :count recent orders share this address; :names distinct recipient names. No orders are blocked.', ['count' => data_get($issue->payload, 'order_count'), 'names' => data_get($issue->payload, 'different_names')]) }}</p>
                            <div class="mt-1 flex flex-wrap gap-2">
                            @foreach (data_get($issue->payload, 'order_numbers', []) as $orderNumber)
                                <a class="text-xs text-indigo-600 dark:text-indigo-400" href="{{ route('orders.timeline', ['order_number' => $orderNumber]) }}">{{ $orderNumber }}</a>
                            @endforeach
                            </div>
                        @endif
                    </td>
                    <td class="px-4 py-3"><x-badge :tone="$issue->priority->tone()">{{ $issue->priority->value }}</x-badge></td>
                    <td class="px-4 py-3">{{ $issue->owner?->name ?? __('Unassigned') }}</td>
                    <td class="px-4 py-3">@if ($issue->due_date) <span class="{{ $issue->due_date->isBefore(today()) && $issue->status->isActive() ? 'font-semibold text-red-600 dark:text-red-400' : '' }}">{{ \App\Support\UiFormat::date($issue->due_date) }}</span>@if ($issue->due_date->isBefore(today()) && $issue->status->isActive()) <x-badge tone="danger">{{ __('Overdue') }}</x-badge> @endif @else — @endif</td>
                    <td class="px-4 py-3">{{ \App\Support\UiFormat::relative($issue->last_seen_at) }}</td>
                    <td class="px-4 py-3">{{ __($issue->status->label()) }}</td>
                    <td class="px-4 py-3">
                        @if (in_array($issue->source_tool, ['delivery_watch', 'shipment_movement'], true) && $issue->status->isActive())
                            <x-button class="mb-2" size="sm" :href="route('carrier-claims.create', ['issue' => $issue->id])">{{ __('Open carrier claim') }}</x-button>
                        @endif
                        @if ($issue->source_tool === 'run_audit' && $issue->status->isActive())
                            <x-button class="mb-2" size="sm" :href="route('orders.remediation.create', ['order_number' => $issue->reference, 'action' => 'refresh_import'])">{{ __('Refresh import / review push') }}</x-button>
                        @endif
                        <form class="flex min-w-64 flex-col gap-2" method="POST" action="{{ route('operational-issues.update', $issue) }}">
                            @csrf @method('PUT')
                            <input type="hidden" name="expected_revision" value="{{ $issue->revision() }}">
                            <div class="flex flex-wrap gap-2">
                            <select class="rounded border border-slate-300 bg-white px-2 py-1 text-xs dark:border-slate-700 dark:bg-slate-900" name="status" aria-label="{{ __('Status') }}">
                                @foreach (\App\Enums\IssueStatus::cases() as $issueStatus)<option value="{{ $issueStatus->value }}" @selected($issue->status === $issueStatus)>{{ __($issueStatus->label()) }}</option>@endforeach
                            </select>
                            <select class="rounded border border-slate-300 bg-white px-2 py-1 text-xs dark:border-slate-700 dark:bg-slate-900" name="priority" aria-label="{{ __('Priority') }}">
                                @foreach (\App\Enums\IssuePriority::cases() as $issuePriority)<option value="{{ $issuePriority->value }}" @selected($issue->priority === $issuePriority)>{{ __($issuePriority->label()) }}</option>@endforeach
                            </select>
                            <select class="rounded border border-slate-300 bg-white px-2 py-1 text-xs dark:border-slate-700 dark:bg-slate-900" name="owner_user_id" aria-label="{{ __('Owner') }}"><option value="">{{ __('Unassigned') }}</option>@foreach ($owners as $owner)<option value="{{ $owner->id }}" @selected($issue->owner_user_id === $owner->id)>{{ $owner->name }}</option>@endforeach</select>
                            <x-button size="sm" type="submit">{{ __('Save') }}</x-button>
                            </div>
                            <label class="flex flex-col gap-1 text-xs text-slate-500 dark:text-slate-400">{{ __('Due date') }}<input class="rounded border border-slate-300 bg-white px-2 py-1 text-xs dark:border-slate-700 dark:bg-slate-900" name="due_date" type="date" value="{{ $issue->due_date?->toDateString() }}"></label>
                            <label class="flex flex-col gap-1 text-xs text-slate-500 dark:text-slate-400">{{ __('Resolution note') }}<textarea class="rounded border border-slate-300 bg-white px-2 py-1 text-xs dark:border-slate-700 dark:bg-slate-900" name="resolution_note" maxlength="1000" rows="2">{{ $issue->resolution_note }}</textarea></label>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td class="px-4 py-8 text-center text-slate-500 dark:text-slate-400" colspan="7">{{ __('No issues match this filter.') }}</td></tr>
            @endforelse
        </x-data-table>

        {{ $issues->links() }}
    </div>
@endsection
