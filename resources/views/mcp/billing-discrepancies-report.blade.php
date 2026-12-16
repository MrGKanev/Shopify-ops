<p class="text-sm">{{ __('Billing records examined on this page') }} · {{ $result['examined'] }}. {{ __('Matched to local labels') }} · {{ $result['matched'] }}.</p>
<x-data-table :headers="['Order', 'Billing record', 'Amount', 'Measured (g)', 'Declared (g)', 'Carrier actual (g)', 'Carrier billable (g)']">
    @forelse ($result['rows'] as $row)
        <tr>
            <th scope="row" class="px-4 py-3 text-left">{{ $row['order_number'] ? '#'.ltrim($row['order_number'], '#') : '—' }}</th>
            <td class="px-4 py-3">
                <a class="underline" href="{{ $row['path'] }}">{{ __(ucfirst(str_replace('_', ' ', $row['type']))) }}</a>
                <div class="text-sm">{{ $row['posted_at'] }} @if ($row['reason']) · {{ $row['reason'] }} @endif</div>
            </td>
            <td class="px-4 py-3">{{ $row['amount'] }} {{ $row['currency'] }}</td>
            <td class="px-4 py-3">{{ $row['measured_g'] ?? '—' }}</td>
            <td class="px-4 py-3">{{ $row['declared_g'] ?? '—' }}</td>
            <td class="px-4 py-3">{{ $row['carrier_actual_g'] ?? '—' }}</td>
            <td class="px-4 py-3">{{ $row['carrier_billable_g'] ?? '—' }}</td>
        </tr>
    @empty
        <tr><td class="p-6" colspan="7"><x-empty-state :title="$result['examined'] ? __('No billing findings on this page.') : __('No imported billing records on this page.')" /></td></tr>
    @endforelse
</x-data-table>
