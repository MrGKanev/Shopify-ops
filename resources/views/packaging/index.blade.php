@extends('layouts.app')

@section('content')
    @php($input = 'mt-2 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950')
    <div class="flex flex-col gap-6">
        <x-page-header title="{{ __('Packaging materials') }}" subtitle="{{ __('Stock of boxes, mailers, inserts and other consumables. It changes only through entries you confirm; nothing is estimated from shipments and Shopify inventory is never changed.') }}">
            <x-button variant="ghost" :href="route('packaging.report')">{{ __('Usage report') }}</x-button>
        </x-page-header>

        <x-data-table :headers="['Material', 'Balance by location', 'Total', 'Default threshold', 'Reorder suggestion']">
            @forelse ($rows as $row)
                @php($material = $row['material'])
                <tr>
                    <td class="px-4 py-3"><a class="font-semibold text-indigo-600 hover:underline dark:text-indigo-400" href="{{ route('packaging.show', $material->id) }}">{{ $material->name }}</a> @unless ($material->active)<x-badge>{{ __('Inactive') }}</x-badge>@endunless</td>
                    <td class="px-4 py-3">@forelse ($row['locations'] as $location => $balance)<div>{{ $location }}: {{ $balance }}</div>@empty<span class="text-slate-500">{{ __('Not counted yet') }}</span>@endforelse</td>
                    <td class="px-4 py-3">@if ($row['total'] === null) — @else {{ $row['total'] }} {{ $material->unit }} @endif @foreach ($row['low'] as $location)<x-badge tone="warn">{{ __('Low stock') }}: {{ $location }}</x-badge>@endforeach</td>
                    <td class="px-4 py-3">{{ $material->low_stock_threshold ?? '—' }}</td>
                    <td class="px-4 py-3">@forelse ($row['suggestions'] as $location => $suggestion)<div>{{ $location }}: {{ __('Order :count', ['count' => $suggestion]) }} {{ $material->unit }}</div>@empty — @endforelse</td>
                </tr>
            @empty
                <tr><td class="px-4 py-8 text-center text-slate-500 dark:text-slate-400" colspan="5">{{ __('No packaging materials yet.') }}</td></tr>
            @endforelse
        </x-data-table>

        <x-card>
            <h3 class="text-lg font-semibold">{{ __('Add material') }}</h3>
            <form class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4" method="POST" action="{{ route('packaging.store') }}">
                @csrf
                @foreach ([['name', 'Name', 'text', old('name'), true], ['unit', 'Unit', 'text', old('unit', 'pcs'), true], ['low_stock_threshold', 'Low-stock threshold', 'number', old('low_stock_threshold'), false], ['reorder_target', 'Reorder up to', 'number', old('reorder_target'), false]] as [$field, $label, $type, $value, $required])
                    <div>
                        <label class="text-sm font-medium" for="{{ $field }}">{{ __($label) }}</label>
                        <input class="{{ $input }}" id="{{ $field }}" name="{{ $field }}" type="{{ $type }}" value="{{ $value }}" @if ($type === 'number') min="0" @endif @required($required)>
                        @error($field)<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                    </div>
                @endforeach
                <div class="sm:col-span-2 lg:col-span-4"><x-button type="submit">{{ __('Add material') }}</x-button></div>
            </form>
        </x-card>
    </div>
@endsection
