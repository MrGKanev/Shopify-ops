<p class="text-sm">{{ __('Latest catalog observation (UTC)') }} · {{ $result['latest_observed_at'] ?? '—' }}</p>
@if (! $result['archive_enabled'])
    <x-empty-state :title="__('Catalog archiving is disabled for this store.')" />
@elseif ($result['latest_observed_at'] === null)
    <x-empty-state :title="__('No catalog observations are available to your account.')" />
@else
    <x-data-table :headers="['Product', 'Variant', 'Price change (minor units)', 'Sellability', 'Observed at (UTC)']">
        @forelse ($result['changes'] as $change)
            @foreach ($change['variants'] as $variant)
                @php
                    $price = $variant['fields']['price'] ?? null;
                    $availability = $variant['fields']['availability'] ?? null;
                @endphp
                <tr>
                    <th scope="row" class="px-4 py-3 text-left">
                        {{ $change['title'] ?? $change['product_id'] }}
                        <div class="text-sm">{{ implode(' · ', array_filter($change['context'], is_scalar(...))) }}</div>
                    </th>
                    <td class="px-4 py-3">{{ $variant['sku'] ?: $variant['variant_id'] }}</td>
                    <td class="px-4 py-3">{{ $price ? $price['before_minor'].' → '.$price['after_minor'].' '.$price['currency'] : '—' }}</td>
                    <td class="px-4 py-3">
                        @if ($availability)
                            {{ $availability['before'] ? __('Available') : __('Unavailable') }} → {{ $availability['after'] ? __('Available') : __('Unavailable') }}
                        @else
                            —
                        @endif
                    </td>
                    <td class="px-4 py-3">{{ $change['observed_at'] }}</td>
                </tr>
            @endforeach
        @empty
            <tr><td class="p-6" colspan="5"><x-empty-state :title="__('No recorded price or sellability changes on this page.')" /></td></tr>
        @endforelse
    </x-data-table>
@endif
