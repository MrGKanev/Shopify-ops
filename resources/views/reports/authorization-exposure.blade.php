@extends('layouts.app')

@php
    $states = ['expired' => ['Expired', 'danger'], 'shipped_uncaptured' => ['Fulfilled, not captured', 'danger'], 'expiring' => ['Expiring soon', 'warn'], 'uncovered' => ['No capturable authorization', 'warn'], 'unverified' => ['Unverified', 'default']];
    $reasons = [
        'no_expiry' => 'Shopify reported no expiry time',
        'unknown_amount' => 'Remaining amount cannot be established',
        'authorization_pending' => 'An authorization is still pending',
        'authorization_expired' => 'The authorization has expired',
        'no_capturable_authorization' => 'Nothing left to capture on any authorization',
        'no_authorization_data' => 'No authorization transaction was returned',
        'transactions_truncated' => 'Too many transactions to read completely',
    ];
    $noteLabels = ['capture_pending' => 'Capture pending', 'capture_failed' => 'A capture failed', 'payment_terms' => 'Has payment terms', 'payment_terms_unknown' => 'Payment terms not checked', 'no_successful_capture' => 'No successful capture'];
    $exclusions = ['manual_payment' => 'Manual payment (such as cash on delivery)', 'payment_terms' => 'Payment terms', 'gift_card' => 'Gift card only', 'no_authorization' => 'No authorization involved'];
@endphp

@section('content')
    <x-report.layout eyebrow="Fulfillment report" title="{{ __('Authorization Exposure') }}" subtitle="Payment authorizations expired or near a verified expiry, and fulfilled orders without a capture." :configuration-error="$configurationError" :report-failed="$reportFailed">
        <x-slot:form>
            <p class="text-sm text-slate-500 dark:text-slate-400">{{ __('Read-only: nothing is captured, cancelled or held, and this list does not stop picking in other systems. Expiry times come only from Shopify transactions; Shopify provides them to Shopify Plus stores, so other stores see authorizations as unverified.') }}</p>
            <x-report.params-form :action="route('reports.authorization-exposure.store')" :fields="['days' => ['label' => 'Warn this many days before expiry', 'type' => 'number', 'value' => $days, 'min' => 1, 'max' => 30]]" submit-label="Check authorizations" />
        </x-slot:form>

        @if ($result)
            <x-report.results export-route="reports.authorization-exposure.export" :export-params="['days' => $result->params['days']]" :truncated="$result->truncated" truncated-message="Results are incomplete: Shopify orders were truncated after :pages pages." :pages="$result->pages">
                <x-slot:heading>{{ __(':rows findings from :orders orders', ['rows' => count($result->rows), 'orders' => $result->scanned]) }}</x-slot:heading>

                <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Checked at :time', ['time' => \App\Support\UiFormat::date($result->meta['checkedAt'], true)]) }} · {{ __('Authorized and not yet due: :count', ['count' => $result->meta['covered']]) }}
                    @foreach ($result->meta['excluded'] as $reason => $count)
                        · {{ __('Not flagged') }}: {{ __($exclusions[$reason]) }} ({{ $count }})
                    @endforeach
                </p>
                @unless ($result->meta['termsAvailable'])
                    <x-alert tone="warn">{{ __('Payment terms could not be read (read_payment_terms scope missing). Check flagged orders for terms before acting.') }}</x-alert>
                @endunless
                @foreach ($result->meta['totals'] as $currency => $sums)
                    <p class="text-sm font-medium">{{ $currency }}:
                        @foreach ($sums as $state => $sum)
                            {{ __($states[$state][0]) }} {{ \App\Support\UiFormat::number((float) $sum, 2) }}@if (! $loop->last) · @endif
                        @endforeach
                    </p>
                @endforeach

                <x-data-table :headers="['Order', 'State', 'Amount', 'Authorization expires', 'Gateway', 'Fulfillment', 'Details']" :rows="$result->rows" empty="No authorizations need attention.">
                    @foreach ($result->rows as $row)
                        <tr>
                            <td class="px-4 py-3 font-semibold"><x-report.shopify-link :id="$row['order_id']">{{ $row['order_number'] }}</x-report.shopify-link></td>
                            <td class="px-4 py-3"><x-badge :tone="$states[$row['state']][1]">{{ __($states[$row['state']][0]) }}</x-badge></td>
                            <td class="px-4 py-3">{{ $row['amount'] === null ? '—' : \App\Support\UiFormat::number((float) $row['amount'], 2).' '.$row['currency'] }}</td>
                            <td class="px-4 py-3">{{ $row['expires_at'] === null ? '—' : \App\Support\UiFormat::date($row['expires_at'], true, $activeStore->shopTimezone()) }}</td>
                            <td class="px-4 py-3">{{ $row['gateway'] ?: '—' }}</td>
                            <td class="px-4 py-3">{{ str_replace('_', ' ', mb_strtolower($row['fulfillment'])) }}</td>
                            <td class="px-4 py-3 text-xs">
                                @if ($row['reason'])<div>{{ __($reasons[$row['reason']]) }}</div>@endif
                                @foreach ($row['notes'] as $note)<div class="text-slate-500 dark:text-slate-400">{{ __($noteLabels[$note]) }}</div>@endforeach
                            </td>
                        </tr>
                    @endforeach
                </x-data-table>
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Verified findings are added to issue triage, where an owner and due date can be set.') }}</p>
                <x-button size="sm" variant="ghost" :href="route('operational-issues.index')">{{ __('Open issue triage') }}</x-button>
            </x-report.results>
        @endif
    </x-report.layout>
@endsection
