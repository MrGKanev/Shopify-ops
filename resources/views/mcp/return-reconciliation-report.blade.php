<x-data-table :headers="['Return', 'Order', 'Received quantity', 'Shopify restocked quantity', 'Restock status', 'Order refund status', 'Last Shopify check']">
    @forelse ($result['rows'] as $row)
        <tr>
            <th scope="row" class="px-4 py-3 text-left">
                <a class="underline" href="{{ $row['receipt_path'] }}">{{ $row['return_gid'] }}</a>
            </th>
            <td class="px-4 py-3">{{ $row['order_number'] ?? '—' }}</td>
            <td class="px-4 py-3">{{ $row['received_quantity'] }}</td>
            <td class="px-4 py-3">{{ $row['restocked_quantity'] ?? '—' }}</td>
            <td class="px-4 py-3">
                {{ __(ucfirst(str_replace('_', ' ', $row['restock_status']))) }}
                @if ($row['case_path'])
                    <a class="block underline" href="{{ $row['case_path'] }}">{{ __('Open case') }}</a>
                @endif
            </td>
            <td class="px-4 py-3">{{ __(ucfirst(str_replace('_', ' ', $row['refund_status']))) }}</td>
            <td class="px-4 py-3">{{ $row['shopify_checked_at'] ?? '—' }}</td>
        </tr>
    @empty
        <tr><td class="p-6" colspan="7"><x-empty-state :title="__('No unreversed warehouse receipts on this page.')" /></td></tr>
    @endforelse
</x-data-table>
