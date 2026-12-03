@extends('layouts.app')

@section('content')
    @php
        $categories = [
            'sale' => 'Sale', 'sale_reversed' => 'Sale reversed', 'sale_updated' => 'Sale changed', 'unsupported_sale' => 'Unsupported sales record',
            'payment_received' => 'Payment received', 'refund_paid' => 'Money refunded', 'store_credit_issued' => 'Store credit issued', 'store_credit_redeemed' => 'Store credit redeemed',
            'gift_card_redeemed' => 'Gift card redeemed', 'gift_card_refunded' => 'Refunded to gift card', 'refund_without_transaction' => 'Refund without payment transaction',
            'test_transaction' => 'Test transaction', 'failed_transaction' => 'Failed transaction', 'pending_transaction' => 'Pending transaction', 'authorization' => 'Authorization or void (no money moved)', 'unsupported_transaction' => 'Unsupported transaction',
            'return' => 'Return opened', 'exchange_item' => 'Exchange item', 'physical_disposition' => 'Returned item processed',
            'ledger_gross' => 'Shopify Payments gross', 'fee' => 'Payment fee', 'payout_share' => 'Order share of payout', 'settlement_unverified' => 'Settlement outside Shopify Payments (unverified)',
            'unsupported_ledger_entry' => 'Unsupported ledger entry', 'unmatched_ledger_entry' => 'Unmatched ledger entry', 'missing_ledger_entry' => 'Ledger entry not found',
        ];
        $sections = [
            'bridge' => ['Sales and settlement bridge', 'No sales or payment records were confirmed.'],
            'settlement' => ['Fees and payouts', 'No Shopify Payments entries were matched.'],
            'pending' => ['Pending', 'Nothing is pending.'],
            'unmatched' => ['Unmatched', 'Nothing is unmatched.'],
            'unsupported' => ['Unsupported', 'No unsupported records.'],
            'info' => ['Other order events (not counted)', 'No other events.'],
        ];
        $totals = [
            'goods_sold' => 'Charges added', 'goods_reversed' => 'Charges reversed', 'sales' => 'Net sales',
            'cash_in' => 'Payments received', 'cash_out' => 'Money refunded', 'credit_in' => 'Store credit and gift cards redeemed', 'credit_out' => 'Store credit and gift cards issued',
            'difference' => 'Unsettled difference', 'reported_outstanding' => 'Outstanding reported by Shopify',
        ];
        $settlementTotals = ['gross' => 'Gross', 'fees' => 'Fees', 'net' => 'Net', 'paid_out' => 'Paid out', 'awaiting_payout' => 'Awaiting payout or unconfirmed'];
    @endphp
    <x-report.layout eyebrow="Financial coverage" :title="__('Sales to Payments Reconciliation')" subtitle="Explain one order's sales, returns, exchanges, store credit, payments, fees and payouts by event date." :configuration-error="$configurationError" :report-failed="$reportFailed" failure-message="The report could not be completed. Check the order number, Shopify permissions and API health.">
        <x-slot:form>
            <x-report.params-form :action="route('reports.sales-reconciliation.store')" submit-label="Reconcile order" :fields="[
                'order_number' => ['label' => 'Order number', 'value' => request('order_number'), 'maxlength' => 65, 'required' => true],
            ]" />
        </x-slot:form>
        <x-alert tone="warn">{{ __('Read-only review. Differences are findings to check, not accounting corrections. Sales are not expected to equal payouts, and currencies are never converted or combined.') }}</x-alert>
        <p class="text-sm text-slate-500 dark:text-slate-400">{{ __('Shopify Payments entries are read only around the payment dates of the order; later disputes or adjustments may be absent.') }}</p>
        @if ($result)
            @if (! $result->meta['found'])
                <x-alert tone="warn">{{ __('No order with this number was found.') }} {{ __('Orders older than 60 days require the read_all_orders permission.') }}</x-alert>
            @else
                <x-report.results export-route="reports.sales-reconciliation.export" :export-params="['order_number' => $result->params['order_number']]" :truncated="$result->truncated" truncated-message="Source coverage is incomplete; see the notes below.">
                    <x-slot:heading><x-report.shopify-link :id="$result->meta['order']['id']">{{ $result->meta['order']['name'] }}</x-report.shopify-link></x-slot:heading>
                    <x-slot:summary>{{ __('Checked at') }}: {{ $result->meta['checkedAt'] }} · {{ $result->meta['timezone'] }}</x-slot:summary>

                    @foreach ($result->meta['notes'] as $note)<x-alert tone="warn">{{ __($note) }}</x-alert>@endforeach

                    <div class="grid gap-4 md:grid-cols-2">
                        @foreach ($result->meta['summaries'] as $summary)
                            <x-card>
                                <h3 class="font-semibold">{{ __('Bridge') }} · {{ $summary['currency'] }}</h3>
                                <dl class="mt-2 text-sm">
                                    @foreach ($totals as $key => $label)
                                        <div class="flex justify-between gap-4"><dt>{{ __($label) }}</dt><dd>{{ $summary[$key] ?? __('Unknown') }}</dd></div>
                                    @endforeach
                                </dl>
                                <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">{{ __('Difference = net sales − payments + refunds − credit redeemed + credit issued.') }}</p>
                                @foreach ($summary['reasons'] as $reason)<p class="mt-1 text-sm text-amber-700 dark:text-amber-400">{{ __($reason) }}</p>@endforeach
                            </x-card>
                        @endforeach
                        @foreach ($result->meta['settlement'] as $summary)
                            <x-card>
                                <h3 class="font-semibold">{{ __('Shopify Payments settlement') }} · {{ $summary['currency'] }}</h3>
                                <dl class="mt-2 text-sm">
                                    @foreach ($settlementTotals as $key => $label)
                                        <div class="flex justify-between gap-4"><dt>{{ __($label) }}</dt><dd>{{ $summary[$key] }}</dd></div>
                                    @endforeach
                                </dl>
                            </x-card>
                        @endforeach
                    </div>

                    <h3 class="text-lg font-semibold">{{ __('Review findings') }}</h3>
                    <x-data-table :headers="['Finding', 'Reference']" :rows="$result->rows" empty="No findings. This does not establish bank reconciliation or completeness.">
                        @foreach ($result->rows as $row)<tr><td class="px-4 py-3">{{ __($row['message']) }}</td><td class="px-4 py-3 break-all">{{ $row['reference'] }}</td></tr>@endforeach
                    </x-data-table>

                    @foreach ($sections as $section => [$title, $empty])
                        @php($entries = array_values(array_filter($result->meta['entries'], fn (array $entry): bool => $entry['section'] === $section)))
                        <h3 class="text-lg font-semibold">{{ __($title) }}</h3>
                        <x-data-table :headers="['Event date', 'Event', 'Amount', 'Units', 'Source']" :rows="$entries" :empty="$empty">
                            @foreach ($entries as $entry)
                                <tr>
                                    <td class="px-4 py-3">{{ $entry['date'] ?? __('Unknown') }}</td>
                                    <td class="px-4 py-3"><div>{{ __($categories[$entry['category']] ?? $entry['category']) }}</div><div class="text-xs text-slate-500">{{ $entry['detail'] }}</div></td>
                                    <td class="px-4 py-3">{{ $entry['amount'] === null ? '—' : $entry['amount'].' '.$entry['currency'] }}</td>
                                    <td class="px-4 py-3">{{ $entry['quantity'] ?? '—' }}</td>
                                    <td class="px-4 py-3 break-all">
                                        @if ($entry['payout_id'] !== '')
                                            <x-report.shopify-link :id="$entry['payout_id']" resource="payments/payouts">{{ __('Payout') }} #{{ $entry['payout_id'] }}</x-report.shopify-link>
                                        @else
                                            <x-report.shopify-link :id="$result->meta['order']['id']">{{ $entry['reference'] ?: '—' }}</x-report.shopify-link>
                                        @endif
                                        @if ($entry['related'] !== '')<div class="text-xs text-slate-500">{{ $entry['related'] }}</div>@endif
                                    </td>
                                </tr>
                            @endforeach
                        </x-data-table>
                    @endforeach
                </x-report.results>
            @endif
        @endif
    </x-report.layout>
@endsection
