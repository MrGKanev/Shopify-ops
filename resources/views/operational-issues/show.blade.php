@extends('layouts.app')

@section('content')
    @php($input = 'mt-2 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950')
    <div class="flex flex-col gap-6">
        <x-page-header :title="$issue->title" :subtitle="$issue->source_tool.' · '.$issue->reference">
            <x-button variant="ghost" :href="route('operational-issues.index')">{{ __('Issue triage') }}</x-button>
        </x-page-header>
        @if ($errors->any())<x-alert tone="error"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-alert>@endif
        @if ($issue->source_tool === 'warehouse_receipt_comparison')
            <x-card>
                <h2 class="mb-3 text-lg font-semibold">{{ __('Warehouse receipt evidence') }}</h2>
                <dl class="grid gap-3 sm:grid-cols-3">
                    <div><dt>{{ __('Order') }}</dt><dd>{{ $issue->payload['order_number'] }}</dd></div>
                    <div><dt>{{ __('Received quantity') }}</dt><dd>{{ $issue->payload['warehouse_quantity'] }}</dd></div>
                    <div><dt>{{ __('Restocked') }}</dt><dd>{{ $issue->payload['restocked_quantity'] }}</dd></div>
                    <div><dt>{{ __('Location') }}</dt><dd>{{ $issue->payload['location_gid'] }}</dd></div>
                    <div><dt>{{ __('Shopify restock records') }}</dt><dd>{{ implode(', ', $issue->payload['disposition_ids']) ?: '—' }}</dd></div>
                </dl>
                <h3 class="mt-5 font-semibold">{{ __('Latest receipt comparison') }}</h3>
                <dl class="mt-2 grid gap-3 sm:grid-cols-3">
                    <div><dt>{{ __('Received quantity') }}</dt><dd>{{ $receiptComparison['warehouse_quantity'] ?? '—' }}</dd></div>
                    <div><dt>{{ __('Restocked') }}</dt><dd>{{ $receiptComparison['restocked_quantity'] }}</dd></div>
                    <div><dt>{{ __('Comparison') }}</dt><dd>{{ __(match ($receiptComparison['status']) {
                        'matched' => 'Quantities match',
                        'restocked_above_receipts' => 'Restock exceeds recorded receipts',
                        'received_above_restock' => 'Receipts exceed Shopify restock',
                        default => 'Physical receipt unverified',
                    }) }}</dd></div>
                    <div><dt>{{ __('Shopify restock records') }}</dt><dd>{{ implode(', ', $receiptComparison['disposition_ids']) ?: '—' }}</dd></div>
                    <div><dt>{{ __('Shopify checked at') }}</dt><dd>{{ $receiptComparison['shopify_checked_at'] ?? '—' }}</dd></div>
                </dl>
                @php($prefill = array_filter(\Illuminate\Support\Arr::only($issue->payload, ['return_gid', 'fulfillment_line_gid', 'location_gid', 'order_number', 'sku', 'location_name'])))
                <x-button class="mt-4" variant="ghost" :href="\Illuminate\Support\Facades\URL::temporarySignedRoute('warehouse-receipts.index', now()->addHour(), $prefill + ['context_store' => $issue->store_id])">{{ __('Warehouse receipts') }}</x-button>
            </x-card>
        @endif
        <div class="grid gap-6 lg:grid-cols-2">
            <x-card>
                <h2 class="text-lg font-semibold">{{ __('Work card') }}</h2>
                <form class="mt-4 flex flex-col gap-4" method="POST" action="{{ route('operational-issues.work-card', $issue) }}">
                    @csrf @method('PUT')
                    <input type="hidden" name="expected_revision" value="{{ old('expected_revision', $issue->revision()) }}">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label>{{ __('Status') }}<select class="{{ $input }}" name="status">@foreach (\App\Enums\IssueStatus::cases() as $status)<option value="{{ $status->value }}" @selected(old('status', $issue->status->value) === $status->value)>{{ __($status->label()) }}</option>@endforeach</select></label>
                        <label>{{ __('Priority') }}<select class="{{ $input }}" name="priority">@foreach (\App\Enums\IssuePriority::cases() as $priority)<option value="{{ $priority->value }}" @selected(old('priority', $issue->priority->value) === $priority->value)>{{ __($priority->label()) }}</option>@endforeach</select></label>
                        <label>{{ __('Owner') }}<select class="{{ $input }}" name="owner_user_id"><option value="">{{ __('Unassigned') }}</option>@foreach ($owners as $owner)<option value="{{ $owner->id }}" @selected((string) old('owner_user_id', $issue->owner_user_id) === (string) $owner->id)>{{ $owner->name }}</option>@endforeach</select></label>
                        <label>{{ __('Due') }}<input class="{{ $input }}" name="due_date" type="date" value="{{ old('due_date', $issue->due_date?->toDateString()) }}"></label>
                    </div>
                    <label>{{ __('Waiting reason') }}<input class="{{ $input }}" name="waiting_reason" maxlength="500" value="{{ old('waiting_reason', $issue->waiting_reason) }}"></label>
                    <label>{{ __('Reminder at (UTC)') }}<input class="{{ $input }}" name="reminder_at" type="datetime-local" value="{{ old('reminder_at', $issue->reminder_at?->utc()->format('Y-m-d\TH:i')) }}"></label>
                    <label>{{ __('Resolution note') }}<textarea class="{{ $input }}" name="resolution_note" maxlength="1000">{{ old('resolution_note', $issue->resolution_note) }}</textarea></label>
                    <fieldset class="flex flex-col gap-3"><legend class="mb-2 font-semibold">{{ __('Checklist') }}</legend>
                        @foreach (old('checklist', $issue->checklist ?? []) as $index => $task)
                            <div class="flex flex-wrap items-center gap-3"><input type="hidden" name="checklist[{{ $index }}][done]" value="0"><input type="checkbox" name="checklist[{{ $index }}][done]" value="1" @checked($task['done']) aria-label="{{ __('Task complete') }}"><input class="min-w-0 grow rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" name="checklist[{{ $index }}][text]" value="{{ $task['text'] }}" maxlength="200" required aria-label="{{ __('Task text') }}"><label class="text-sm"><input type="checkbox" name="checklist[{{ $index }}][remove]" value="1"> {{ __('Remove task') }}</label></div>
                        @endforeach
                        <label>{{ __('Add task') }}<input class="{{ $input }}" name="new_task" maxlength="200" value="{{ old('new_task') }}"></label>
                    </fieldset>
                    <x-button type="submit">{{ __('Save work card') }}</x-button>
                </form>
            </x-card>
            <div class="flex flex-col gap-6">
                <x-card>
                    <h2 class="text-lg font-semibold">{{ __('Internal comment') }}</h2>
                    <form class="mt-4 flex flex-col gap-4" method="POST" action="{{ route('operational-issues.comments', $issue) }}">@csrf
                        <label>{{ __('Comment') }}<textarea class="{{ $input }}" name="body" required maxlength="4000">{{ old('body') }}</textarea></label>
                        <label>{{ __('Mention colleagues') }}<select class="{{ $input }}" name="mentions[]" multiple size="4">@foreach ($owners as $owner)<option value="{{ $owner->id }}" @selected(in_array($owner->id, old('mentions', [])))>{{ $owner->name }}</option>@endforeach</select></label>
                        <x-button type="submit">{{ __('Add comment') }}</x-button>
                    </form>
                </x-card>
                <x-card>
                    <h2 class="text-lg font-semibold">{{ __('Case history') }}</h2>
                    <ol class="mt-4 flex flex-col gap-4">
                        @forelse ($entries as $entry)
                            <li class="border-b border-slate-200 pb-4 dark:border-slate-800">
                                <div class="flex flex-wrap gap-2 text-sm"><x-badge>{{ __(ucfirst($entry->kind)) }}</x-badge><span>{{ $entry->author?->name ?? __('System') }}</span><time>{{ $entry->created_at->format('Y-m-d H:i') }} UTC</time></div>
                                @if ($entry->body)<p class="mt-2 whitespace-pre-wrap break-words">{{ $entry->body }}</p>@endif
                                @if (data_get($entry->metadata, 'mentions'))<p class="mt-2 text-sm">{{ __('Mentioned') }}: {{ implode(', ', $entry->metadata['mentions']) }}</p>@endif
                                @foreach (data_get($entry->metadata, 'changes', []) as $field => $value)
                                    @unless ($field === 'checklist' || $field === 'resolution_note')<p class="mt-1 break-words text-xs">{{ __(ucfirst(str_replace('_', ' ', $field))) }}: {{ is_scalar($value) ? $value : '—' }}</p>@endunless
                                @endforeach
                                @if (is_array(data_get($entry->metadata, 'changes.checklist')))
                                    <ul class="mt-2 text-sm">@foreach ($entry->metadata['changes']['checklist'] as $task)<li>{{ $task['done'] ? '✓' : '○' }} {{ $task['text'] }}</li>@endforeach</ul>
                                @endif
                                @if ($entry->duration_seconds !== null)<p class="mt-2 text-sm">{{ __('Resolution time (hours)') }}: {{ round($entry->duration_seconds / 3600, 1) }}</p>@endif
                            </li>
                        @empty<li>{{ __('No case history yet.') }}</li>@endforelse
                    </ol>
                    <div class="mt-4">{{ $entries->links() }}</div>
                </x-card>
            </div>
        </div>
    </div>
@endsection
