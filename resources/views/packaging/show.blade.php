@extends('layouts.app')

@section('content')
    @php($input = 'mt-2 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950')
    <div class="flex flex-col gap-6">
        <x-page-header :title="$material->name" subtitle="{{ __('Every entry is kept. Correct a mistake by reversing it and recording it again.') }}">
            <x-button variant="ghost" :href="route('packaging.index')">{{ __('All materials') }}</x-button>
            <x-button variant="ghost" :href="route('packaging.report', ['material' => $material->id])">{{ __('Usage report') }}</x-button>
        </x-page-header>

        @if ($balances !== [])
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ($balances as $location => $balance)
                    <x-stat-tile :label="$location" :value="$balance.' '.$material->unit" />
                @endforeach
            </div>
        @endif

        @if ($balances !== [])
            <x-card>
                <h3 class="text-lg font-semibold">{{ __('Levels by location') }}</h3>
                <p class="mt-1 text-sm text-slate-500">{{ __('Leave both fields empty to use the material defaults.') }}</p>
                @foreach (['location', 'low_stock_threshold', 'reorder_target'] as $field)
                    @error($field)<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                @endforeach
                @foreach ($balances as $location => $balance)
                    @php($level = $material->locationLevels->firstWhere('location', $location))
                    <form class="mt-4 grid gap-4 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1fr)_auto] sm:items-end" method="POST" action="{{ route('packaging.levels.update', $material->id) }}">
                        @csrf @method('PUT')
                        <input type="hidden" name="location" value="{{ $location }}">
                        <div class="text-sm font-medium">
                            {{ $location }}
                            @if ($material->isLow((string) $location, $balance))<x-badge tone="warn">{{ __('Low stock') }}</x-badge>@endif
                        </div>
                        <label class="text-sm">{{ __('Low-stock threshold') }}<input class="{{ $input }}" name="low_stock_threshold" type="number" min="0" value="{{ $level?->low_stock_threshold }}" placeholder="{{ $material->low_stock_threshold }}"></label>
                        <label class="text-sm">{{ __('Reorder up to') }}<input class="{{ $input }}" name="reorder_target" type="number" min="1" value="{{ $level?->reorder_target }}" placeholder="{{ $material->reorder_target }}"></label>
                        <x-button type="submit">{{ __('Save') }}</x-button>
                    </form>
                @endforeach
            </x-card>
        @endif

        <x-card>
            <h3 class="text-lg font-semibold">{{ __('Package recipes') }}</h3>
            <p class="mt-1 text-sm text-slate-500">{{ __('Set units of this material per package type. Enter zero to remove a recipe.') }}</p>
            @foreach ($recipes as $recipe)
                <p class="mt-2 text-sm">{{ $recipe->package_type }} · {{ $recipe->quantity }} {{ $material->unit }}</p>
            @endforeach
            <form class="mt-4 flex flex-wrap items-end gap-4" method="POST" action="{{ route('packaging.recipes.save', $material->id) }}">
                @csrf @method('PUT')
                <label class="text-sm">{{ __('Package type') }}<input class="{{ $input }}" name="package_type" value="{{ old('package_type') }}" maxlength="80" required></label>
                <label class="text-sm">{{ __('Units per package') }}<input class="{{ $input }}" name="recipe_quantity" type="number" min="0" max="1000000" value="{{ old('recipe_quantity') }}" required></label>
                <x-button type="submit">{{ __('Save recipe') }}</x-button>
            </form>
            @error('package_type')<x-alert tone="error">{{ $message }}</x-alert>@enderror
            @error('recipe_quantity')<x-alert tone="error">{{ $message }}</x-alert>@enderror
        </x-card>

        @error('reversal')<x-alert tone="error">{{ $message }}</x-alert>@enderror
        @error('reason')<x-alert tone="error">{{ $message }}</x-alert>@enderror

        <x-card>
            <h3 class="text-lg font-semibold">{{ __('Record stock entry') }}</h3>
            <p class="mt-1 text-sm text-slate-500">{{ __('Quantity means: the amount counted (opening or physical count), received or used. An adjustment takes a signed change, for example -3, and needs a note.') }}</p>
            <form class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3" method="POST" action="{{ route('packaging.entries.store', $material->id) }}">
                @csrf
                <input type="hidden" name="submission_key" value="{{ old('submission_key', $submissionKey) }}">
                <div>
                    <label class="text-sm font-medium" for="type">{{ __('Entry type') }}</label>
                    <select class="{{ $input }}" id="type" name="type" required>
                        @foreach (\App\Models\PackagingEntry::RECORDABLE as $type)<option value="{{ $type }}" @selected(old('type') === $type)>{{ __(\App\Models\PackagingEntry::LABELS[$type]) }}</option>@endforeach
                    </select>
                    @error('type')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label class="text-sm font-medium" for="location">{{ __('Location') }}</label>
                    <input class="{{ $input }}" id="location" name="location" required maxlength="80" list="packaging-locations" value="{{ old('location') }}">
                    <datalist id="packaging-locations">@foreach ($locations as $location)<option value="{{ $location }}"></option>@endforeach</datalist>
                    @error('location')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label class="text-sm font-medium" for="quantity">{{ __('Quantity') }}</label>
                    <input class="{{ $input }}" id="quantity" name="quantity" type="number" step="1" required value="{{ old('quantity') }}">
                    @error('quantity')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label class="text-sm font-medium" for="occurred_on">{{ __('Date') }}</label>
                    <input class="{{ $input }}" id="occurred_on" name="occurred_on" type="date" required max="{{ today()->toDateString() }}" value="{{ old('occurred_on', today()->toDateString()) }}">
                    @error('occurred_on')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label class="text-sm font-medium" for="note">{{ __('Note') }}</label>
                    <input class="{{ $input }}" id="note" name="note" maxlength="255" value="{{ old('note') }}">
                    @error('note')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2 lg:col-span-3">
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="confirmed" value="1" required> {{ __('I confirm this matches what physically happened.') }}</label>
                    @error('confirmed')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2 lg:col-span-3"><x-button type="submit">{{ __('Record entry') }}</x-button></div>
            </form>
        </x-card>

        <x-data-table :headers="['Date', 'Location', 'Entry type', 'Change', 'Balance', 'Details', 'Correction']">
            @forelse ($history as $row)
                @php($entry = $row['entry'])
                <tr>
                    <td class="px-4 py-3">{{ \App\Support\UiFormat::date($entry->occurred_on) }}</td>
                    <td class="px-4 py-3">{{ $entry->location }}</td>
                    <td class="px-4 py-3">{{ __(\App\Models\PackagingEntry::LABELS[$entry->type]) }} @if ($entry->reversal)<x-badge tone="warn">{{ __('Reversed') }}</x-badge>@endif</td>
                    <td class="px-4 py-3">{{ $entry->quantity > 0 ? '+' : '' }}{{ $entry->quantity }}</td>
                    <td class="px-4 py-3">{{ $row['balance'] }}</td>
                    <td class="px-4 py-3">
                        @if ($entry->type === \App\Models\PackagingEntry::COUNT)<div>{{ __('Expected :expected, counted :counted', ['expected' => $row['expected'], 'counted' => $entry->counted_quantity]) }}</div>@endif
                        <div>{{ $entry->note }}</div>
                        <div class="text-xs text-slate-500">{{ $entry->user?->name }}</div>
                    </td>
                    <td class="px-4 py-3">
                        @if ($entry->type !== \App\Models\PackagingEntry::REVERSAL && ! $entry->reversal)
                            <form class="flex gap-2" method="POST" action="{{ route('packaging.entries.reverse', [$material->id, $entry->id]) }}">
                                @csrf
                                <input class="rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs dark:border-slate-700 dark:bg-slate-950" name="reason" required maxlength="255" placeholder="{{ __('Reason') }}" aria-label="{{ __('Reason') }}">
                                <x-button type="submit" variant="danger" size="sm">{{ __('Reverse') }}</x-button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td class="px-4 py-8 text-center text-slate-500 dark:text-slate-400" colspan="7">{{ __('No entries yet. Start with an opening count.') }}</td></tr>
            @endforelse
        </x-data-table>

        <x-card>
            <h3 class="text-lg font-semibold">{{ __('Material settings') }}</h3>
            <p class="mt-1 text-sm text-slate-500">{{ __('The threshold and target are the default for every location without its own levels.') }}</p>
            <form class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4" method="POST" action="{{ route('packaging.update', $material->id) }}">
                @csrf @method('PUT')
                @foreach ([['name', 'Name', 'text', true], ['unit', 'Unit', 'text', true], ['low_stock_threshold', 'Low-stock threshold', 'number', false], ['reorder_target', 'Reorder up to', 'number', false]] as [$field, $label, $type, $required])
                    <div>
                        <label class="text-sm font-medium" for="{{ $field }}">{{ __($label) }}</label>
                        <input class="{{ $input }}" id="{{ $field }}" name="{{ $field }}" type="{{ $type }}" value="{{ old($field, $material->getAttribute($field)) }}" @if ($type === 'number') min="0" @endif @required($required)>
                        @error($field)<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                    </div>
                @endforeach
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="active" value="1" @checked($material->active)> {{ __('Active') }}</label>
                <div class="sm:col-span-2 lg:col-span-4"><x-button type="submit">{{ __('Save material') }}</x-button></div>
            </form>
        </x-card>
    </div>
@endsection
