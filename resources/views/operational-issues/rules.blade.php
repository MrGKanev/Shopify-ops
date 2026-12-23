@extends('layouts.app')

@section('content')
    @php($input = 'mt-2 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950')
    <div class="flex flex-col gap-6">
        <x-page-header :title="__('Issue workflow rules')" :subtitle="__('Assign new and reopened cases by source. Escalations notify a colleague once per case cycle.')"><x-button variant="ghost" :href="route('operational-issues.index')">{{ __('Issue triage') }}</x-button></x-page-header>
        @if ($errors->any())<x-alert tone="error"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-alert>@endif
        <x-alert>{{ __('Assignment and deadlines apply to new or reopened cases. Enabled escalation rules also cover existing active cases. Notifications appear in Issue triage.') }}</x-alert>
        <x-card>
            <h2 class="text-lg font-semibold">{{ __('Create or replace a source rule') }}</h2>
            <form class="mt-4 grid items-end gap-4 sm:grid-cols-2 lg:grid-cols-3" method="POST" action="{{ route('admin.issue-workflows.store') }}">@csrf
                <label>{{ __('Source tool') }}<input class="{{ $input }}" name="source_tool" list="issue-sources" value="{{ old('source_tool') }}" required maxlength="100" placeholder="run_audit"><datalist id="issue-sources">@foreach ($sources as $source)<option value="{{ $source }}">@endforeach</datalist></label>
                @foreach (['owner_user_id' => 'Owner', 'escalation_user_id' => 'Escalate to'] as $field => $label)
                    <label>{{ __($label) }}<select class="{{ $input }}" name="{{ $field }}" @required($field === 'escalation_user_id')><option value="">{{ __('Choose colleague') }}</option>@foreach ($owners as $owner)<option value="{{ $owner->id }}" @selected((string) old($field) === (string) $owner->id)>{{ $owner->name }}</option>@endforeach</select></label>
                @endforeach
                <label>{{ __('Due after (calendar days)') }}<input class="{{ $input }}" type="number" name="due_days" value="{{ old('due_days', 1) }}" required min="0" max="365"></label>
                <label>{{ __('Escalate after (hours)') }}<input class="{{ $input }}" type="number" name="escalation_hours" value="{{ old('escalation_hours', 24) }}" required min="1" max="8760"></label>
                <label>{{ __('Enabled') }}<select class="{{ $input }}" name="enabled"><option value="1" @selected(old('enabled', '1') === '1')>{{ __('Yes') }}</option><option value="0" @selected(old('enabled') === '0')>{{ __('No') }}</option></select></label>
                <x-button type="submit">{{ __('Save rule') }}</x-button>
            </form>
        </x-card>
        <x-data-table :headers="['Source tool', 'Owner', 'Due after (calendar days)', 'Escalate after (hours)', 'Escalate to', 'Enabled', 'Action']">
            @forelse ($rules as $rule)<tr>
                <td class="px-4 py-3">{{ $rule->source_tool }}</td><td class="px-4 py-3">{{ $owners->firstWhere('id', $rule->owner_user_id)?->name ?? '—' }}</td><td class="px-4 py-3">{{ $rule->due_days }}</td><td class="px-4 py-3">{{ $rule->escalation_hours }}</td><td class="px-4 py-3">{{ $owners->firstWhere('id', $rule->escalation_user_id)?->name ?? '—' }}</td><td class="px-4 py-3">{{ __($rule->enabled ? 'Yes' : 'No') }}</td>
                <td class="px-4 py-3"><form method="POST" action="{{ route('admin.issue-workflows.destroy', $rule) }}" data-confirm="{{ __('Delete this workflow rule?') }}">@csrf @method('DELETE')<x-button type="submit" size="sm" variant="danger">{{ __('Delete') }}</x-button></form></td>
            </tr>@empty<tr><td colspan="7" class="p-6"><x-empty-state :title="__('No workflow rules yet.')">{{ __('Add a rule for a source such as run_audit or shipstation_sync.') }}</x-empty-state></td></tr>@endforelse
        </x-data-table>
    </div>
@endsection
