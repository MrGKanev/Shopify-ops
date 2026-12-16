<p class="text-sm">{{ __('Previous period') }} · {{ $result['previous_window']['start_date'] }} – {{ $result['previous_window']['end_date'] }}.</p>
@if ($result['status'] === 'no_current_authorization')
    <x-empty-state :title="__('Connect your Klaviyo account to see its archived reports.')">
        <x-button variant="ghost" :href="route('mcp-settings.index')">{{ __('MCP connections') }}</x-button>
    </x-empty-state>
@else
    <p class="text-sm">{{ __('Latest archived report') }} · {{ $result['latest_observed_at']?->toIso8601String() ?? '—' }}.
        {{ __('Archived scopes in current and previous period') }} · {{ $result['current_scopes'] }} / {{ $result['previous_scopes'] }}.</p>
    @if ($result['partial'])
        <x-alert tone="warn">{{ __('The comparison covers a limited set of archived reports.') }}</x-alert>
    @endif
    @forelse ($result['comparisons'] as $comparison)
        <h3 class="font-semibold">{{ $comparison['tool'] === 'get_campaign_report' ? __('Campaigns') : __('Flows') }} · {{ $comparison['context']['currency'] }} · {{ $comparison['context']['attribution_window'] }}</h3>
        <p class="text-sm">{{ __('Comparable groups shown') }} · {{ count($comparison['groups']) }} / {{ $comparison['comparable_groups'] }}.
            {{ __('Observed reports') }} · {{ $comparison['current_observed_at']->toIso8601String() }} / {{ $comparison['previous_observed_at']->toIso8601String() }}.</p>
        <x-data-table :headers="['Campaign or flow', 'Metric', 'Recipients (current / previous)', 'Current period', 'Previous period', 'Change']">
            @php
                $metrics = ['delivered', 'bounced', 'bounced_rate', 'unsubscribes', 'conversions', 'conversion_value'];
                $rows = [];
                foreach ($comparison['groups'] as $group) {
                    $name = implode(' · ', array_filter($group['groupings'], is_scalar(...)));
                    foreach (array_intersect_key($group['metrics'], array_flip($metrics)) as $key => $metric) {
                        $rows[$key][] = [$name, $metric, $group['metrics']['recipients'] ?? null];
                    }
                }
            @endphp
            @forelse ($rows as $metricKey => $metricRows)
                @foreach (collect($metricRows)->sortByDesc(fn (array $row) => abs($row[1]['change'])) as [$name, $metric, $recipients])
                    <tr>
                        <th scope="row" class="px-4 py-3 text-left">{{ $name ?: '—' }}</th>
                        <td class="px-4 py-3">{{ __(ucfirst(str_replace('_', ' ', $metricKey))) }}</td>
                        <td class="px-4 py-3">{{ $recipients ? $recipients['current'].' / '.$recipients['previous'] : '—' }}</td>
                        <td class="px-4 py-3">{{ $metric['current'] }}</td>
                        <td class="px-4 py-3">{{ $metric['previous'] }}</td>
                        <td class="px-4 py-3">{{ $metric['change'] > 0 ? '+' : '' }}{{ $metric['change'] }}</td>
                    </tr>
                @endforeach
            @empty
                <tr><td class="p-6" colspan="6"><x-empty-state :title="__('No matching metrics for these archived groups.')" /></td></tr>
            @endforelse
        </x-data-table>
    @empty
        <x-empty-state :title="__('No comparable Klaviyo reports for these periods.')" />
    @endforelse
@endif
