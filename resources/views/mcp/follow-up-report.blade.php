@php
    $columns = match ($report) {
        'duplicate-shipment-charges' => ['Order', 'Observed labels', 'Shipments with repeated charges', 'Charges and credits'],
        'voided-labels-without-credit' => ['Order', 'Shipment', 'Void observed at', 'Charge', 'Net label credit', 'Outstanding refund', 'Review date'],
        'post-push-changes' => ['Order', 'Changed fields', 'ShipStation status', 'Last verified', 'Locally observed label'],
        'carrier-service-delays' => ['Carrier', 'Service', 'Checks', 'First scan samples', 'Median hours to first scan', 'Delivery samples', 'Median hours to delivery'],
        'klaviyo-report-gaps' => ['Campaign or flow', 'Status', 'Latest archived report end', 'Last observed'],
        'packed-awaiting-handoff' => ['Order', 'Shipment', 'Warehouse', 'Carrier', 'Hours since packing', 'Last shipment check'],
        'expensive-shipments' => ['Order', 'Shipment', 'Comparison group', 'Net shipping cost', 'Peer median', 'Above median', 'Peers'],
        'refunds-without-receipt' => ['Order', 'Refund status', 'Return', 'Status', 'Last observed'],
        'klaviyo-flows-needing-review' => ['Flow', 'Recipients (current / previous)', 'Recipient drop (%)', 'Bounce share (current / previous)', 'Observed reports'],
        'catalog-sale-issues' => ['Product', 'Variant', 'Market', 'Finding', 'Last observed'],
        'catalog-market-differences' => ['Product', 'Variant', 'Differences', 'Market observations'],
    };
    $empty = match (true) {
        ($result['status'] ?? null) === 'no_current_authorization' => 'Connect your Klaviyo account to see its archived reports.',
        ($result['archive_enabled'] ?? true) === false => 'Catalog archiving is disabled for this store.',
        ($result['examined'] ?? $result['entities_examined'] ?? null) === 0 => 'No local records available on this page.',
        default => 'No findings in the local records on this page.',
    };
@endphp
@if (in_array($report, ['klaviyo-report-gaps', 'klaviyo-flows-needing-review'], true))
    <p class="text-sm">{{ __('Previous period') }} · {{ $result['previous_window']['start_date'] }} – {{ $result['previous_window']['end_date'] }}.</p>
@endif
@if ($report === 'voided-labels-without-credit')
    <p class="text-sm">{{ __('Void records examined') }} · {{ $result['examined'] }}. {{ __('Unverified billing match') }} · {{ $result['unverified'] }}.</p>
@endif
@if ($report === 'expensive-shipments')
    <p class="text-sm">{{ __('Billing records examined on this page') }} · {{ $result['examined'] }}. {{ __('Shipments with usable comparison data') }} · {{ $result['cohort_samples'] }}.</p>
@endif
@if (($result['partial'] ?? false) || ($result['billing_partial'] ?? false))
    <x-alert tone="warn">{{ __('Some local records were outside this report’s processing limit.') }}</x-alert>
@endif
<x-data-table :headers="$columns">
    @forelse ($result['rows'] as $row)
        <tr>
            @switch($report)
                @case('duplicate-shipment-charges')
                    <th scope="row" class="px-4 py-3 text-left">#{{ ltrim($row['order_number'], '#') }}</th>
                    <td class="px-4 py-3">{{ $row['active_label_count'] }}</td>
                    <td class="px-4 py-3">{{ $row['duplicate_charged_shipments'] }}</td>
                    <td class="px-4 py-3">
                        @foreach ($row['billing_groups'] as $billing)
                            <p>#{{ $billing['shipment_id'] }} · {{ __('Charges') }} {{ $billing['charges'] }} {{ $billing['currency'] }} · {{ __('Credits') }} {{ $billing['credits'] }} · {{ __('Net label credit') }} {{ $billing['refunds'] }}</p>
                        @endforeach
                    </td>
                    @break
                @case('voided-labels-without-credit')
                    <th scope="row" class="px-4 py-3 text-left"><a class="underline" href="{{ $row['path'] }}">#{{ ltrim($row['order_number'], '#') }}</a></th>
                    <td class="px-4 py-3">{{ $row['shipment_id'] }}</td>
                    <td class="px-4 py-3">{{ $row['void_observed_at']->toIso8601String() }}</td>
                    <td class="px-4 py-3">{{ $row['charge'] }} {{ $row['currency'] }}</td>
                    <td class="px-4 py-3">{{ $row['net_label_refund'] }} {{ $row['currency'] }}</td>
                    <td class="px-4 py-3">{{ $row['outstanding_refund'] ?? '—' }}</td>
                    <td class="px-4 py-3">{{ $row['due_date'] }}</td>
                    @break
                @case('post-push-changes')
                    <th scope="row" class="px-4 py-3 text-left"><a class="underline" href="{{ $row['path'] }}">#{{ $row['order_number'] }}</a></th>
                    <td class="px-4 py-3">{{ implode(', ', array_map(fn (string $field) => __(match ($field) {
                        'items' => 'Items', 'quantities' => 'Quantities', 'shipping_address' => 'Shipping address',
                        'requestedShippingService' => 'Requested shipping service',
                    }), $row['changed_fields'])) ?: '—' }}</td>
                    <td class="px-4 py-3">{{ $row['shipstation_status'] ?? '—' }}</td>
                    <td class="px-4 py-3">{{ $row['last_seen_at']?->toIso8601String() ?? '—' }}</td>
                    <td class="px-4 py-3">{{ $row['observed_shipment_id'] ?? '—' }} @if ($row['last_label_check_at']) · {{ $row['last_label_check_at']->toIso8601String() }} @endif</td>
                    @break
                @case('carrier-service-delays')
                    <th scope="row" class="px-4 py-3 text-left">{{ $row['carrier'] }}</th>
                    <td class="px-4 py-3">{{ $row['service_code'] ?? '—' }}</td>
                    <td class="px-4 py-3">{{ $row['checks'] }}</td>
                    <td class="px-4 py-3">{{ $row['scan_samples'] }}</td>
                    <td class="px-4 py-3">{{ $row['median_scan_hours'] ?? '—' }}</td>
                    <td class="px-4 py-3">{{ $row['delivery_samples'] }}</td>
                    <td class="px-4 py-3">{{ $row['median_delivery_hours'] ?? '—' }}</td>
                    @break
                @case('klaviyo-report-gaps')
                    <th scope="row" class="px-4 py-3 text-left">{{ __($row['kind'] === 'campaign' ? 'Campaign' : 'Flow') }} · {{ $row['id'] }}</th>
                    <td class="px-4 py-3">{{ __(ucfirst(str_replace('_', ' ', $row['status']))) }}</td>
                    <td class="px-4 py-3">{{ $row['latest_report_end'] ?? '—' }}</td>
                    <td class="px-4 py-3">{{ $row['last_observed_at']->toIso8601String() }}</td>
                    @break
                @case('packed-awaiting-handoff')
                    <th scope="row" class="px-4 py-3 text-left"><a class="underline" href="{{ $row['path'] }}">#{{ $row['order_number'] }}</a></th>
                    <td class="px-4 py-3">{{ $row['shipment_id'] }}</td>
                    <td class="px-4 py-3">{{ $row['warehouse_id'] ?? '—' }}</td>
                    <td class="px-4 py-3">{{ $row['carrier'] }}</td>
                    <td class="px-4 py-3">{{ $row['hours_since_packing'] }}</td>
                    <td class="px-4 py-3">{{ $row['last_checked_at']->toIso8601String() }}</td>
                    @break
                @case('expensive-shipments')
                    <th scope="row" class="px-4 py-3 text-left"><a class="underline" href="{{ $row['path'] }}">#{{ $row['order_number'] }}</a></th>
                    <td class="px-4 py-3">{{ $row['shipment_id'] }}</td>
                    <td class="px-4 py-3">{{ $row['carrier'] }} · {{ $row['service'] }} · {{ $row['destination_country'] }} · {{ $row['weight_band_start_g'] }}–{{ $row['weight_band_start_g'] + 499 }} g</td>
                    <td class="px-4 py-3">{{ $row['net_cost'] }} {{ $row['currency'] }}</td>
                    <td class="px-4 py-3">{{ $row['peer_median'] }}</td>
                    <td class="px-4 py-3">{{ $row['above_median'] }}</td>
                    <td class="px-4 py-3">{{ $row['peer_count'] }}</td>
                    @break
                @case('refunds-without-receipt')
                    <th scope="row" class="px-4 py-3 text-left"><a class="underline" href="https://{{ $store->shopify_store }}.myshopify.com/admin/orders/{{ $row['shopify_id'] }}">#{{ $row['order_number'] }}</a></th>
                    <td class="px-4 py-3">{{ $row['refund_status'] ?? '—' }}</td>
                    <td class="px-4 py-3">
                        @if ($row['receipt_path'])
                            <a class="underline" href="{{ $row['receipt_path'] }}">{{ $row['return_gid'] }}</a>
                        @else
                            —
                        @endif
                    </td>
                    <td class="px-4 py-3">{{ $row['status'] === 'return_link_unverified' ? __('Return link unverified') : __('No local warehouse receipt') }}</td>
                    <td class="px-4 py-3">{{ $row['observed_at']->toIso8601String() }}</td>
                    @break
                @case('klaviyo-flows-needing-review')
                    <th scope="row" class="px-4 py-3 text-left">{{ $row['name'] }}<div class="text-sm">{{ implode(' · ', $row['groupings']) }}</div></th>
                    <td class="px-4 py-3">{{ $row['recipients']['current'] }} / {{ $row['recipients']['previous'] }}</td>
                    <td class="px-4 py-3">{{ $row['recipient_drop_pct'] }}%</td>
                    <td class="px-4 py-3">{{ $row['current_bounce_pct'] ?? '—' }} / {{ $row['previous_bounce_pct'] ?? '—' }}</td>
                    <td class="px-4 py-3">{{ $row['report_observed_at']->toIso8601String() }}</td>
                    @break
                @case('catalog-sale-issues')
                    <th scope="row" class="px-4 py-3 text-left">{{ $row['title'] ?? $row['product_id'] }}</th>
                    <td class="px-4 py-3">{{ $row['sku'] ?: $row['variant_id'] }}</td>
                    <td class="px-4 py-3">{{ $row['country'] }} @if ($row['language']) · {{ $row['language'] }} @endif</td>
                    <td class="px-4 py-3">{{ implode(', ', array_map(fn (string $issue) => __($issue), $row['issues'])) }}</td>
                    <td class="px-4 py-3">{{ $row['observed_at']->toIso8601String() }}</td>
                    @break
                @case('catalog-market-differences')
                    <th scope="row" class="px-4 py-3 text-left">{{ $row['title'] ?? $row['product_id'] }}</th>
                    <td class="px-4 py-3">{{ $row['sku'] ?: $row['variant_id'] }} @if ($row['language']) · {{ $row['language'] }} @endif</td>
                    <td class="px-4 py-3">
                        @if ($row['price_differs'])<div>{{ __('Price') }}</div>@endif
                        @if ($row['sellability_differs'])<div>{{ __('Sellability') }}</div>@endif
                    </td>
                    <td class="px-4 py-3">
                        @foreach ($row['offers'] as $offer)
                            <p>{{ $offer['country'] }} · @if ($offer['amount_minor'] !== null) {{ $offer['amount_minor'] }} {{ $offer['currency'] }} ({{ __('minor units') }}) · @endif
                                {{ $offer['available'] === null ? '—' : ($offer['available'] ? __('Available') : __('Unavailable')) }} · {{ $offer['observed_at']->toIso8601String() }}</p>
                        @endforeach
                    </td>
                    @break
            @endswitch
        </tr>
    @empty
        <tr><td class="p-6" colspan="{{ count($columns) }}"><x-empty-state :title="__($empty)" /></td></tr>
    @endforelse
</x-data-table>
