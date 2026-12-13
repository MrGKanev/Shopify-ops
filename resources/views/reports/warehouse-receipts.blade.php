@extends('layouts.app')

@section('content')
    <div class="flex flex-col gap-6">
        <x-page-header :title="__('Warehouse receipts')" :subtitle="__('Record physically received return items at the receiving location.')">
            <x-button variant="ghost" :href="route('reports.return-rma')">{{ __('Return / RMA Tracker') }}</x-button>
        </x-page-header>
        @if ($errors->any())<x-alert tone="error" role="alert">{{ $errors->first() }}</x-alert>@endif
        <x-card>
            <h2 id="receipt-heading" class="mb-4 text-lg font-semibold">{{ __('Record warehouse receipt') }}</h2>
            <p id="receipt-help" class="mb-4 text-sm">{{ __('Use a unique reference per physical receipt line. Use full Shopify IDs for the return, fulfillment line and location.') }}</p>
            @if ($context !== [])
                <dl class="mb-4 grid gap-2 text-sm sm:grid-cols-3">
                    @foreach (['order_number' => 'Order', 'sku' => 'SKU', 'location_name' => 'Location'] as $field => $label)
                        @if (! empty($context[$field]))
                            <div><dt class="font-semibold">{{ __($label) }}</dt><dd>{{ $context[$field] }}</dd></div>
                        @endif
                    @endforeach
                </dl>
            @endif
            <form method="POST" action="{{ route('warehouse-receipts.store') }}" class="grid gap-4 sm:grid-cols-2" aria-labelledby="receipt-heading" aria-describedby="receipt-help">
                @csrf
                @foreach (['reference' => 'Receipt reference', 'return_gid' => 'Shopify Return ID', 'fulfillment_line_gid' => 'Shopify fulfillment line ID', 'location_gid' => 'Shopify location ID', 'quantity' => 'Received quantity'] as $field => $label)
                    <div class="flex flex-col gap-1">
                        <label for="receipt-{{ $field }}">{{ __($label) }}</label>
                        <input id="receipt-{{ $field }}" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" name="{{ $field }}" value="{{ old($field, $filter[$field] ?? '') }}" required
                            @if ($field === 'quantity') type="number" min="1" max="10000" step="1" @else type="text" maxlength="100" @endif
                            @error($field) aria-invalid="true" aria-describedby="receipt-{{ $field }}-error" @enderror>
                        @error($field)<span id="receipt-{{ $field }}-error" class="text-sm">{{ $message }}</span>@enderror
                    </div>
                @endforeach
                <div class="sm:col-span-2"><x-button type="submit">{{ __('Record receipt') }}</x-button></div>
            </form>
        </x-card>

        <x-data-table :headers="['Reference', 'Return', 'Fulfillment line', 'Location', 'Quantity', 'Recorded at', 'Action']" :rows="$receipts" empty="No warehouse receipts recorded.">
            @foreach ($receipts as $receipt)
                <tr>
                    <td class="px-4 py-3">{{ $receipt->reference }}</td>
                    <td class="px-4 py-3">{{ basename($receipt->return_gid) }}</td>
                    <td class="px-4 py-3">{{ basename($receipt->fulfillment_line_gid) }}</td>
                    <td class="px-4 py-3">{{ basename($receipt->location_gid) }}</td>
                    <td class="px-4 py-3">{{ $receipt->reverses_id === null ? $receipt->quantity : -$receipt->quantity }}</td>
                    <td class="px-4 py-3">{{ $receipt->created_at }}</td>
                    <td class="px-4 py-3">
                        @if ($receipt->reverses_id === null && ! $receipt->reversal_exists)
                            <form method="POST" action="{{ route('warehouse-receipts.reverse', $receipt) }}" class="flex flex-col items-start gap-2">
                                @csrf
                                <label><input type="checkbox" required> {{ __('Confirm reversal') }}</label>
                                <x-button type="submit" variant="danger" size="sm">{{ __('Reverse receipt') }}</x-button>
                            </form>
                        @elseif ($receipt->reverses_id !== null)
                            {{ __('Reversal') }}
                        @else
                            {{ __('Reversed') }}
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-data-table>
        {{ $receipts->links() }}
    </div>
@endsection
