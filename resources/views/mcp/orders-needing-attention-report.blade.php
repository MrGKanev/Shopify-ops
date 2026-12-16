<p class="text-sm">{{ __('Orders examined on this page') }} · {{ $result['examined'] }}. {{ __('Import grace (hours)') }} · {{ $result['paid_grace_hours'] }}. {{ __('Partial fulfillment stall (days)') }} · {{ $result['partial_stall_days'] }}.</p>
<x-data-table :headers="['Order', 'Finding', 'Since', 'Last order observation', 'Last shipment check']">
    @forelse ($result['rows'] as $row)
        <tr>
            <th scope="row" class="px-4 py-3 text-left">
                <a class="underline" href="https://{{ $store->shopify_store }}.myshopify.com/admin/orders/{{ $row['shopify_id'] }}">#{{ $row['order_number'] }}</a>
            </th>
            <td class="px-4 py-3">{{ __(match ($row['finding']) {
                'paid_without_local_shipment' => 'Paid without local shipment evidence',
                'partial_without_progress' => 'Partial fulfillment without progress',
                'cancelled_with_active_label' => 'Cancelled with a non-voided label check',
            }) }}</td>
            <td class="px-4 py-3">{{ $row['since']?->copy()->timezone($store->shopTimezone())->toDateTimeString() ?? '—' }}</td>
            <td class="px-4 py-3">{{ $row['order_observed_at']->copy()->timezone($store->shopTimezone())->toDateTimeString() }}</td>
            <td class="px-4 py-3">{{ $row['shipment_checked_at']?->setTimezone($store->shopTimezone())->toDateTimeString() ?? '—' }}</td>
        </tr>
    @empty
        <tr><td class="p-6" colspan="5"><x-empty-state :title="$result['examined'] ? __('No order findings on this page.') : __('No saved order observations on this page.')" /></td></tr>
    @endforelse
</x-data-table>
