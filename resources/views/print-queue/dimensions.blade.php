@extends('layouts.app')

@section('content')
    @php
        $fieldLabels = ['length' => __('Length'), 'width' => __('Width'), 'height' => __('Height')];
        $problemLabels = ['missing' => __('not entered'), 'zero' => __('zero'), 'invalid' => __('unreadable value')];
    @endphp
    <div class="flex flex-col gap-6">
        <x-page-header title="{{ __('Missing package dimensions') }}" subtitle="{{ __('Open ShipStation orders without a usable length, width or height. Read-only; it does not stop label creation.') }}" />

        <x-card>
            <form method="GET" action="{{ route('print-queue.dimensions') }}">
                <input type="hidden" name="generate" value="1">
                <x-button type="submit">{{ __('Check open orders') }}</x-button>
            </form>
            <p class="mt-3 text-sm">{{ __('Checks all orders awaiting shipment or on hold at the moment of the run. Orders awaiting payment are not checked. Labels can still be created in ShipStation without dimensions.') }}</p>
        </x-card>

        @if ($failure === 'configuration')<x-alert tone="warn">{{ __('ShipStation is not configured completely for this store.') }}</x-alert>@endif
        @if ($failure === 'lookup')<x-alert tone="error">{{ __('The open orders could not be read completely, so no list is shown. This does not mean that all orders have dimensions. Try again later.') }}</x-alert>@endif

        @if ($result)
            @if ($result['checked'] === 0)
                <x-alert tone="warn">{{ __('ShipStation returned no open orders, so nothing was checked.') }}</x-alert>
            @else
                <p class="text-sm">{{ __('Checked :checked open orders; :count with missing dimensions. Read at :time.', ['checked' => $result['checked'], 'count' => count($result['rows']), 'time' => $result['read_at']]) }}</p>
                @if ($result['rows'] === [])
                    <x-alert tone="ok">{{ __('All checked orders have length, width and height above zero.') }}</x-alert>
                @else
                    <x-data-table :headers="['Order', 'Status', 'Problem', 'Actions']">
                        @foreach ($result['rows'] as $row)
                            <tr class="border-t border-slate-200 align-top dark:border-slate-800">
                                <td class="px-4 py-3 font-semibold">{{ $row['number'] !== '' ? $row['number'] : 'ID '.$row['id'] }}</td>
                                <td class="px-4 py-3">{{ __($row['status']) }}</td>
                                <td class="px-4 py-3">@foreach ($row['problems'] as $field => $problem)<div>{{ $fieldLabels[$field] }}: {{ $problemLabels[$problem] }}</div>@endforeach</td>
                                <td class="px-4 py-3">@if ($row['number'] !== '')<a class="font-medium text-indigo-600 hover:underline dark:text-indigo-400" href="{{ route('orders.spot-check', ['prefill' => $row['number']]) }}">{{ __('Spot-check') }}</a>@endif</td>
                            </tr>
                        @endforeach
                    </x-data-table>
                @endif
            @endif
        @endif
    </div>
@endsection
