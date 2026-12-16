<div class="grid gap-4 sm:grid-cols-2">
    <x-stat-tile label="ShipStation imports beyond grace" :value="$result['shipstation_import']['beyond_grace']">
        <x-slot:sub>
            {{ __('Last successful run') }} · {{ $result['shipstation_import']['last_success_at']?->toIso8601String() ?? '—' }}
            <a class="block underline" href="{{ $result['shipstation_import']['path'] }}">{{ __('Import freshness') }}</a>
        </x-slot:sub>
    </x-stat-tile>
    <x-stat-tile label="Shopify webhook failures in 24 hours" :value="$result['shopify_webhooks']['failed_last_24_hours']">
        <x-slot:sub>{{ __('Latest Shopify event (UTC)') }} · {{ $result['shopify_webhooks']['last_received_at'] ?? '—' }}</x-slot:sub>
    </x-stat-tile>
</div>
<x-data-table :headers="['Archive profile', 'Status', 'Last successful refresh', 'Scheduled retry or refresh']">
    @forelse ($result['profiles'] as $profile)
        <tr>
            <th scope="row" class="px-4 py-3 text-left">{{ __($profile['provider'] === 'shopify_catalog' ? 'Shopify Catalog' : 'Klaviyo') }} · {{ __(ucfirst(str_replace('_', ' ', $profile['tool']))) }}</th>
            <td class="px-4 py-3">{{ __(ucfirst(str_replace('_', ' ', $profile['health']))) }}</td>
            <td class="px-4 py-3">{{ $profile['last_success_at'] ?? '—' }}</td>
            <td class="px-4 py-3">{{ $profile['next_attempt_at'] ?? '—' }}</td>
        </tr>
    @empty
        <tr><td class="p-6" colspan="4"><x-empty-state :title="__('No archive refresh profiles available.')" /></td></tr>
    @endforelse
</x-data-table>
