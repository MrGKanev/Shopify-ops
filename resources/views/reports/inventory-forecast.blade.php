@extends('layouts.app')

@section('content')
    <x-report.layout eyebrow="Inventory report" title="{{ __('Inventory forecast') }}" subtitle="Estimate days until stock reaches zero from the last 30 days of paid-order sales." :configuration-error="$configurationError" :report-failed="$reportFailed" failure-message="The forecast could not be completed. Check Shopify and try again.">
        <x-slot:form>
            <x-card>
                <ul class="list-disc space-y-1 pl-5 text-sm text-slate-600 dark:text-slate-300">
                    <li>{{ __('Only tracked variants with overselling disabled are included.') }}</li>
                    <li>{{ __('Daily rate equals units sold in 30 days divided by 30.') }}</li>
                    <li>{{ __('Critical means fewer than 7 days; low stock means 7–13 days.') }}</li>
                </ul>
            </x-card>

            <x-report.params-form :action="route('reports.inventory-forecast.store')" submit-label="Run forecast" />
        </x-slot:form>

        @if ($result)
            <x-report.results>
                <x-slot:heading>{{ $result->meta['products'] }} {{ __('products ·') }} {{ $result->meta['variants'] }} {{ __('variants ·') }} {{ \App\Support\UiFormat::count($result->meta['orders'], 'orders') }}</x-slot:heading>

                <div class="flex flex-wrap gap-2 text-sm">
                    <span>{{ $result->params['startDate'] }} → {{ $result->params['endDate'] }}</span>
                    @if ($result->meta['critical'])
                        <x-badge tone="danger">{{ $result->meta['critical'] }} {{ __('critical') }}</x-badge>
                    @endif
                    @if ($result->meta['warning'])
                        <x-badge tone="warn">{{ $result->meta['warning'] }} {{ __('low stock') }}</x-badge>
                    @endif
                </div>
                @if ($result->meta['productsTruncated'] || $result->meta['ordersTruncated'])
                    <x-alert tone="warn">
                        {{ __('Results are incomplete.') }}
                        @if ($result->meta['productsTruncated'])
                            {{ __('Product catalogue stopped after :pages pages.', ['pages' => $result->meta['productPages']]) }}
                        @endif
                        @if ($result->meta['ordersTruncated'])
                            {{ __('Orders stopped after :pages pages.', ['pages' => $result->meta['orderPages']]) }}
                        @endif
                    </x-alert>
                @endif

                @if (! empty($result->meta['aliasConflicts']))
                    <x-alert tone="warn">{{ __('Forecast excluded mapped SKUs with missing or ambiguous master inventory:') }} {{ implode(', ', $result->meta['aliasConflicts']) }}</x-alert>
                @endif
                @php($suggests = isset($result->rows[0]['reorder_status']))
                @if ($suggests)
                    <x-alert tone="ok">{{ __('Suggested order = sales for lead time, safety and cover days, minus stock and inbound due within lead and safety days, raised to the minimum and whole cases. Nothing is ordered automatically.') }}</x-alert>
                @endif
                <x-data-table :headers="$suggests ? ['SKU', 'Product / variant', 'Stock', 'Sold', 'Daily rate', 'Days to zero', 'Suggested order'] : ['SKU', 'Product / variant', 'Stock', 'Sold', 'Daily rate', 'Days to zero']" :rows="$result->rows" empty="No stock-out risk was detected.">
                    @foreach ($result->rows as $row)
                        <tr class="{{ $row['days_to_zero'] !== null && $row['days_to_zero'] < 7 ? 'bg-red-50 dark:bg-red-950/30' : ($row['days_to_zero'] !== null && $row['days_to_zero'] < 14 ? 'bg-amber-50 dark:bg-amber-950/30' : '') }}">
                            <td class="px-4 py-3 font-mono">{{ $row['sku'] ?: '—' }}@if (! empty($row['source_skus']))<div class="text-xs text-slate-500">{{ __('Source SKUs') }}: {{ implode('; ', $row['source_skus']) }}</div>@endif</td>
                            <td class="px-4 py-3">
                                <x-report.shopify-link resource="products" :id="$row['product_id']" class="font-semibold">{{ $row['product_title'] ?: __('Untitled product') }}</x-report.shopify-link>
                                <div class="text-slate-500">{{ $row['variant_title'] ?: __('Default') }}</div>
                            </td>
                            <td class="px-4 py-3">{{ $row['stock'] }}</td>
                            <td class="px-4 py-3">{{ $row['sold_30d'] }}</td>
                            <td class="px-4 py-3 font-mono">{{ \App\Support\UiFormat::number($row['daily_rate'], 2) }}{{ __('/day') }}</td>
                            <td class="px-4 py-3 font-semibold">
                                @if ($row['stock'] <= 0)
                                    {{ __('Out of stock') }}
                                @elseif ($row['days_to_zero'] !== null)
                                    {{ $row['days_to_zero'] }} {{ __('days') }}
                                @else
                                    —
                                @endif
                            </td>
                            @if ($suggests)
                                <td class="px-4 py-3">
                                    @if ($row['reorder_status'] === 'ok')
                                        <div class="font-semibold">{{ $row['reorder_quantity'] }}</div>
                                        <div class="text-xs text-slate-500">{{ $row['reorder_supplier'] }} · {{ __('needed :needed for :lead+:safety+:cover days, inbound :inbound', ['needed' => $row['reorder_needed'], 'lead' => $row['reorder_lead_time_days'], 'safety' => $row['reorder_safety_days'], 'cover' => $row['reorder_cover_days'], 'inbound' => $row['reorder_inbound']]) }}</div>
                                        @if ($row['reorder_minimum_quantity'] || $row['reorder_case_pack'])
                                            <div class="text-xs text-slate-500">{{ __('Minimum :minimum, case of :pack', ['minimum' => $row['reorder_minimum_quantity'] ?? '—', 'pack' => $row['reorder_case_pack'] ?? '—']) }}</div>
                                        @endif
                                        @if ($row['reorder_inbound_later'] || $row['reorder_inbound_overdue'])
                                            <div class="text-xs text-amber-700 dark:text-amber-300">{{ __('Not counted: :later arriving later, :overdue overdue', ['later' => $row['reorder_inbound_later'], 'overdue' => $row['reorder_inbound_overdue']]) }}</div>
                                        @endif
                                    @else
                                        <div class="text-xs text-slate-500">{{ match ($row['reorder_status']) {
                                            'duplicate_sku' => __('Several variants share this SKU'),
                                            'incomplete_sales' => __('Sales data is incomplete'),
                                            default => __('No supplier settings'),
                                        } }}</div>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </x-data-table>
            </x-report.results>
        @endif
    </x-report.layout>
@endsection
