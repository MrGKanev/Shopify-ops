<p class="text-sm">{{ __('Shipment records examined') }} · {{ $result['shipments_checked'] }}. {{ __('Latest check (UTC)') }} · {{ $result['latest_check_at'] ?? '—' }}</p>
<x-data-table :headers="['Order', 'Shipment', 'Carrier', 'Status', 'Last movement (UTC)', 'Last check (UTC)', 'Case']">
    @forelse ($result['rows'] as $row)
        <tr>
            <th scope="row" class="px-4 py-3 text-left">#{{ $row['order_number'] }}</th>
            <td class="px-4 py-3">{{ $row['shipment_id'] }}</td>
            <td class="px-4 py-3">{{ $row['carrier'] ?? '—' }}</td>
            <td class="px-4 py-3">{{ $row['classification'] === 'no_acceptance_record' ? __('No carrier acceptance recorded') : __('No recent movement') }}</td>
            <td class="px-4 py-3">{{ $row['last_progress_at']?->utc()->toDateTimeString() ?? '—' }}</td>
            <td class="px-4 py-3">{{ $row['checked_at']->utc()->toDateTimeString() }}</td>
            <td class="px-4 py-3">
                @if ($row['case_path'])
                    <a class="underline" href="{{ $row['case_path'] }}">{{ __('Open case') }}</a>
                @endif
            </td>
        </tr>
    @empty
        <tr><td class="p-6" colspan="7"><x-empty-state :title="$result['shipments_checked'] ? __('No stalled shipments on this page.') : __('No local shipment checks in this period.')" /></td></tr>
    @endforelse
</x-data-table>
