@extends('layouts.app')

@section('content')
    @php($input = 'mt-2 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950')
    <div class="flex flex-col gap-6">
        <x-page-header title="{{ __('Packaging usage') }}" subtitle="{{ __('Start balance + opening count + received - used + adjusted + count difference = end balance. Only confirmed entries are included.') }}">
            <x-button variant="ghost" :href="route('packaging.index')">{{ __('All materials') }}</x-button>
        </x-page-header>

        <x-card>
            <form class="flex flex-wrap items-end gap-4" method="GET" action="{{ route('packaging.report') }}">
                @foreach (['from' => 'From', 'to' => 'To'] as $field => $label)
                    <div>
                        <label class="text-sm font-medium" for="{{ $field }}">{{ __($label) }}</label>
                        <input class="{{ $input }}" id="{{ $field }}" name="{{ $field }}" type="date" value="{{ $filters[$field] }}">
                        @error($field)<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                    </div>
                @endforeach
                <div>
                    <label class="text-sm font-medium" for="material">{{ __('Material') }}</label>
                    <select class="{{ $input }}" id="material" name="material">
                        <option value="">{{ __('All') }}</option>
                        @foreach ($materials as $material)<option value="{{ $material->id }}" @selected($filters['material'] === $material->id)>{{ $material->name }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label class="text-sm font-medium" for="location">{{ __('Location') }}</label>
                    <select class="{{ $input }}" id="location" name="location">
                        <option value="">{{ __('All') }}</option>
                        @foreach ($locations as $location)<option value="{{ $location }}" @selected($filters['location'] === $location)>{{ $location }}</option>@endforeach
                    </select>
                </div>
                <x-button type="submit">{{ __('Filter') }}</x-button>
                <a class="pb-2 font-medium text-indigo-600 hover:underline dark:text-indigo-400" href="{{ route('packaging.report.export', array_filter($filters)) }}">{{ __('Download CSV') }}</a>
            </form>
        </x-card>

        <x-data-table :headers="['Material', 'Location', 'Start balance', 'Opening count', 'Received', 'Used', 'Adjusted', 'Count difference', 'End balance']">
            @forelse ($rows as $row)
                <tr>
                    <td class="px-4 py-3">{{ $row['material'] }} <span class="text-xs text-slate-500">{{ $row['unit'] }}</span></td>
                    <td class="px-4 py-3">{{ $row['location'] }}</td>
                    @foreach (['start', 'opening', 'received', 'used', 'adjusted', 'count_difference', 'end'] as $column)<td class="px-4 py-3">{{ $row[$column] }}</td>@endforeach
                </tr>
            @empty
                <tr><td class="px-4 py-8 text-center text-slate-500 dark:text-slate-400" colspan="9">{{ __('No entries for these filters.') }}</td></tr>
            @endforelse
        </x-data-table>
        @if ($estimates !== [])
            <x-card>
                <h3 class="text-lg font-semibold">{{ __('Estimated packaging usage') }}</h3>
                <p class="text-sm text-slate-500">{{ __('Estimates apply current recipes to confirmed single-package label links by first local observation date. Confirmed stock balances are shown separately above.') }}</p>
                <x-data-table :headers="['Material', 'Package type', 'Matched packages', 'Estimated usage']" :rows="$estimates">
                    @foreach ($estimates as $estimate)
                        <tr>
                            <td class="px-4 py-3">{{ $estimate['material'] }}</td>
                            <td class="px-4 py-3">{{ $estimate['package_type'] }}</td>
                            <td class="px-4 py-3">{{ $estimate['packages'] }}</td>
                            <td class="px-4 py-3">{{ $estimate['estimated'] }} {{ $estimate['unit'] }}</td>
                        </tr>
                    @endforeach
                </x-data-table>
            </x-card>
        @endif
    </div>
@endsection
