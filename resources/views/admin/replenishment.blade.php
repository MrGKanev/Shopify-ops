@extends('layouts.app')

@section('content')
    @php($input = 'w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-slate-900 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100')
    <div class="flex flex-col gap-6">
        <x-page-header eyebrow="Settings" :title="__('Replenishment')" :subtitle="__('Supplier, SKU and inbound stock inputs for the suggested order in Inventory Forecast.')" />
        <x-alert tone="ok">{{ __('Quantities are store totals, not per location. Nothing here orders stock or changes Shopify inventory.') }}</x-alert>
        @if ($errors->any())<x-alert tone="error">{{ $errors->first() }}</x-alert>@endif

        <x-card>
            <h2 class="mb-3 font-semibold">{{ __('Suppliers') }}</h2>
            <form method="POST" action="{{ route('admin.replenishment.suppliers.store') }}" class="grid items-end gap-3 md:grid-cols-5">
                @csrf
                <label class="text-sm">{{ __('Name') }}<input class="{{ $input }}" name="name" maxlength="100" required></label>
                <label class="text-sm">{{ __('Lead time (days)') }}<input class="{{ $input }}" type="number" name="lead_time_days" min="0" max="730" required></label>
                <label class="text-sm">{{ __('Safety (days)') }}<input class="{{ $input }}" type="number" name="safety_days" min="0" max="730" value="0" required></label>
                <label class="text-sm">{{ __('Cover (days)') }}<input class="{{ $input }}" type="number" name="cover_days" min="0" max="730" required></label>
                <x-button type="submit">{{ __('Save') }}</x-button>
            </form>
            <p class="mt-2 text-sm text-slate-500">{{ __('Saving an existing name or SKU replaces its values.') }}</p>
        </x-card>
        <x-data-table :headers="['Name', 'Lead time (days)', 'Safety (days)', 'Cover (days)', 'SKUs', '']" :rows="$suppliers" empty="No suppliers yet.">
            @foreach ($suppliers as $supplier)
                <tr>
                    <td class="px-4 py-3">{{ $supplier->name }}</td>
                    <td class="px-4 py-3">{{ $supplier->lead_time_days }}</td>
                    <td class="px-4 py-3">{{ $supplier->safety_days }}</td>
                    <td class="px-4 py-3">{{ $supplier->cover_days }}</td>
                    <td class="px-4 py-3">{{ $supplier->items_count }}</td>
                    <td class="px-4 py-3">
                        <form method="POST" action="{{ route('admin.replenishment.suppliers.destroy', $supplier->id) }}" data-confirm="{{ __('Remove this supplier?') }}">@csrf @method('DELETE')<x-button type="submit" variant="ghost">{{ __('Remove') }}</x-button></form>
                    </td>
                </tr>
            @endforeach
        </x-data-table>

        <x-card>
            <h2 class="mb-3 font-semibold">{{ __('SKU settings') }}</h2>
            <form method="POST" action="{{ route('admin.replenishment.items.store') }}" class="grid items-end gap-3 md:grid-cols-4">
                @csrf
                <label class="text-sm">SKU<input class="{{ $input }}" name="sku" maxlength="255" required></label>
                <label class="text-sm">{{ __('Supplier') }}<select class="{{ $input }}" name="supplier_id" required>@foreach ($suppliers as $supplier)<option value="{{ $supplier->id }}">{{ $supplier->name }}</option>@endforeach</select></label>
                <label class="text-sm">{{ __('Minimum order quantity') }}<input class="{{ $input }}" type="number" name="minimum_quantity" min="1"></label>
                <label class="text-sm">{{ __('Units per case') }}<input class="{{ $input }}" type="number" name="case_pack" min="1"></label>
                <label class="text-sm">{{ __('Lead time (days)') }}<input class="{{ $input }}" type="number" name="lead_time_days" min="0" max="730"></label>
                <label class="text-sm">{{ __('Safety (days)') }}<input class="{{ $input }}" type="number" name="safety_days" min="0" max="730"></label>
                <label class="text-sm">{{ __('Cover (days)') }}<input class="{{ $input }}" type="number" name="cover_days" min="0" max="730"></label>
                <x-button type="submit">{{ __('Save') }}</x-button>
            </form>
            <p class="mt-2 text-sm text-slate-500">{{ __('Leave the day fields empty to use the supplier\'s values. With SKU aliases, enter the master SKU.') }}</p>
            <form method="POST" action="{{ route('admin.replenishment.items.import') }}" enctype="multipart/form-data" class="mt-4 flex flex-wrap items-end gap-3">
                @csrf
                <label class="text-sm">{{ __('CSV file') }}<input class="{{ $input }}" type="file" name="file" accept=".csv,text/csv" required></label>
                <x-button type="submit" variant="ghost">{{ __('Import') }}</x-button>
            </form>
            <p class="mt-2 text-sm text-slate-500">{{ __('Columns') }}: <code>{{ implode(',', \App\Application\Reports\ImportReplenishmentItems::HEADERS) }}</code></p>
        </x-card>
        <x-data-table :headers="['SKU', 'Supplier', 'Minimum order quantity', 'Units per case', 'Lead / safety / cover', '']" :rows="$items->items()" empty="No SKU settings yet.">
            @foreach ($items as $item)
                <tr>
                    <td class="px-4 py-3 font-mono">{{ $item->sku }}</td>
                    <td class="px-4 py-3">{{ $item->supplier->name }}</td>
                    <td class="px-4 py-3">{{ $item->minimum_quantity ?? '—' }}</td>
                    <td class="px-4 py-3">{{ $item->case_pack ?? '—' }}</td>
                    <td class="px-4 py-3">{{ $item->lead_time_days ?? $item->supplier->lead_time_days }} / {{ $item->safety_days ?? $item->supplier->safety_days }} / {{ $item->cover_days ?? $item->supplier->cover_days }}</td>
                    <td class="px-4 py-3">
                        <form method="POST" action="{{ route('admin.replenishment.items.destroy', $item->id) }}" data-confirm="{{ __('Remove this replenishment item?') }}">@csrf @method('DELETE')<x-button type="submit" variant="ghost">{{ __('Remove') }}</x-button></form>
                    </td>
                </tr>
            @endforeach
        </x-data-table>
        {{ $items->links() }}

        <x-card>
            <h2 class="mb-3 font-semibold">{{ __('Inbound stock') }}</h2>
            <form method="POST" action="{{ route('admin.replenishment.inbound.store') }}" class="grid items-end gap-3 md:grid-cols-4">
                @csrf
                <label class="text-sm">SKU<input class="{{ $input }}" name="sku" maxlength="255" required></label>
                <label class="text-sm">{{ __('Quantity') }}<input class="{{ $input }}" type="number" name="quantity" min="1" required></label>
                <label class="text-sm">{{ __('Expected on') }}<input class="{{ $input }}" type="date" name="expected_on" required></label>
                <x-button type="submit">{{ __('Add') }}</x-button>
            </form>
            <p class="mt-2 text-sm text-slate-500">{{ __('Mark a delivery as received once Shopify stock includes it.') }}</p>
        </x-card>
        <x-data-table :headers="['SKU', 'Quantity', 'Expected on', '']" :rows="$inbound" empty="No inbound stock.">
            @foreach ($inbound as $delivery)
                <tr>
                    <td class="px-4 py-3 font-mono">{{ $delivery->sku }}</td>
                    <td class="px-4 py-3">{{ $delivery->quantity }}</td>
                    <td class="px-4 py-3">{{ $delivery->expected_on->toDateString() }}</td>
                    <td class="flex gap-2 px-4 py-3">
                        <form method="POST" action="{{ route('admin.replenishment.inbound.receive', $delivery->id) }}">@csrf<x-button type="submit">{{ __('Received') }}</x-button></form>
                        <form method="POST" action="{{ route('admin.replenishment.inbound.destroy', $delivery->id) }}" data-confirm="{{ __('Remove this inbound delivery?') }}">@csrf @method('DELETE')<x-button type="submit" variant="ghost">{{ __('Remove') }}</x-button></form>
                    </td>
                </tr>
            @endforeach
        </x-data-table>
    </div>
@endsection
