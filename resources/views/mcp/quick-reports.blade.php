@extends('layouts.app')

@section('content')
    @php
        $reports = [
            'briefing' => ['Operations briefing', 'See the past seven days of operations and the current case workload.'],
            'weekly-trends' => ['Weekly comparison', 'Compare the last seven completed days with the seven before them.'],
            'recent-orders' => ['Recently observed orders', 'See the latest saved payment and fulfillment status for each observed order.'],
            'package-evidence' => ['Missing package evidence', 'Find shipments with missing packing, weight or billing records.'],
            'klaviyo-weekly' => ['Klaviyo weekly report', 'Compare campaigns and flows across the last two completed seven-day periods.'],
            'stalled-shipments' => ['Shipments without movement', 'Find labels without carrier acceptance and shipments with no recent progress.'],
            'billing-discrepancies' => ['Billing discrepancies', 'Review imported adjustments and weight differences on matched labels.'],
            'catalog-changes' => ['Catalog changes', 'Review locally observed changes in variant prices and sellability.'],
            'orders-needing-attention' => ['Orders needing attention', 'Find paid orders without local shipment evidence, stalled partial fulfillment and cancelled orders with active label checks.'],
            'return-reconciliation' => ['Returns to reconcile', 'Compare warehouse receipts, saved Shopify restock checks and recorded refunds.'],
            'delayed-refreshes' => ['Delayed refreshes', 'Check missed archive runs, ShipStation import delays and Shopify webhook failures.'],
            'duplicate-shipment-charges' => ['Duplicate labels and charges', 'Review multiple labels per order and repeated base charges for a shipment.'],
            'voided-labels-without-credit' => ['Voided labels without credit', 'Review voided labels with a missing or overdue imported credit.'],
            'post-push-changes' => ['Changes after ShipStation push', 'See verified order changes and the last observed label state.'],
            'carrier-service-delays' => ['Carrier and service delays', 'Compare median times and sample counts for scans and delivery.'],
            'klaviyo-report-gaps' => ['Klaviyo report gaps', 'Find campaigns or flows with missing or incompatible weekly archive coverage.'],
            'catalog-market-differences' => ['Catalog by market', 'Review observed price and sellability differences across countries.'],
            'packed-awaiting-handoff' => ['Packed and awaiting handoff', 'Review packed orders with a checked label and no carrier scan.'],
            'expensive-shipments' => ['Expensive shipments', 'Compare imported shipping costs with similar shipments.'],
            'refunds-without-receipt' => ['Refunds without a warehouse receipt', 'Find refunded orders with an expected return and no matched receipt.'],
            'klaviyo-flows-needing-review' => ['Klaviyo flows for review', 'See live flows with lower recipient counts or more bounces.'],
            'catalog-sale-issues' => ['Catalog sale issues', 'Find market observations with missing prices or sellability data.'],
            'archive-refresh' => ['Archive refresh status', 'See the latest refresh and progress for your archive connections.'],
        ];
    @endphp

    <div class="flex flex-col gap-6">
        <x-page-header :title="__('Quick reports')" :subtitle="__('Run a report using local records for :store.', ['store' => $store->shopify_store])" />
        <div @class(['grid gap-4 md:grid-cols-3', 'order-last' => $result !== null])>
            @foreach ($reports as $key => [$title, $description])
                <x-card>
                    <h2 class="text-lg font-semibold">{{ __($title) }}</h2>
                    <p class="mt-2 text-sm">{{ __($description) }}</p>
                    <x-button class="mt-4" :variant="$report === $key ? 'primary' : 'ghost'" :href="route('mcp-quick-reports.index', $key)" :aria-current="$report === $key ? 'page' : null">
                        {{ __('Run :report', ['report' => __($title)]) }}
                    </x-button>
                </x-card>
            @endforeach
        </div>

        @if ($result !== null)
            <section class="flex flex-col gap-4" aria-labelledby="quick-report-title">
                <h2 id="quick-report-title" class="text-xl font-semibold">{{ __($reports[$report][0]) }}</h2>
                @php
                    $window = $result['window'] ?? $result['operations']['window'] ?? null;
                @endphp
                @if ($window)
                    <p class="text-sm">{{ $window['start_date'] }} – {{ $window['end_date'] }} ({{ $window['timezone'] }})</p>
                @endif

                @if ($report === 'briefing')
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <x-stat-tile label="Active cases now" :value="$result['case_workload']['active_count']" />
                        <x-stat-tile label="Overdue cases" :value="$result['case_workload']['overdue_count']" />
                        <x-stat-tile label="Shipment exceptions" :value="$result['operations']['shipments']['exceptions']" />
                        <x-stat-tile label="Warehouse receipts" :value="$result['operations']['returns']['receipts']" />
                    </div>
                    @if ($result['case_workload']['overdue_examples'])
                        <x-data-table :headers="['Case', 'Due date']">
                            @foreach ($result['case_workload']['overdue_examples'] as $case)
                                <tr>
                                    <td class="px-4 py-3"><a class="underline" href="{{ $case['path'] }}">{{ $case['title'] }}</a></td>
                                    <td class="px-4 py-3">{{ $case['due_date'] }}</td>
                                </tr>
                            @endforeach
                        </x-data-table>
                    @endif
                @elseif ($report === 'weekly-trends')
                    @php
                        $current = $result['current'];
                        $previous = $result['previous'];
                        $metrics = [
                            'shipment_checks' => 'Shipment checks',
                            'shipment_exceptions' => 'Shipment exceptions',
                            'weight_compared' => 'Package weights compared',
                            'weight_different' => 'Package weight discrepancies',
                            'receipts' => 'Warehouse receipts',
                        ];
                    @endphp
                    <p class="text-sm">{{ __('Dates use the store timezone.') }} {{ $result['timezone'] }}</p>
                    <x-data-table :headers="['Metric', $current['start'].' – '.$current['end'], $previous['start'].' – '.$previous['end']]">
                        <tr>
                            <th scope="row" class="px-4 py-3 text-left">{{ __('Days with saved totals') }}</th>
                            <td class="px-4 py-3">{{ $current['materialized_days'] }} / {{ $current['calendar_days'] }}</td>
                            <td class="px-4 py-3">{{ $previous['materialized_days'] }} / {{ $previous['calendar_days'] }}</td>
                        </tr>
                        @foreach ($metrics as $metric => $label)
                            <tr>
                                <th scope="row" class="px-4 py-3 text-left">{{ __($label) }}</th>
                                <td class="px-4 py-3">{{ $current['materialized_days'] ? $current['totals'][$metric] : '—' }}</td>
                                <td class="px-4 py-3">{{ $previous['materialized_days'] ? $previous['totals'][$metric] : '—' }}</td>
                            </tr>
                        @endforeach
                    </x-data-table>
                @elseif ($report === 'recent-orders')
                    <x-data-table :headers="['Order', 'Payment status', 'Fulfillment status', 'Last observed']">
                        @forelse ($result['orders'] as $order)
                            <tr>
                                <th scope="row" class="px-4 py-3 text-left">#{{ $order['order_number'] }}</th>
                                <td class="px-4 py-3">{{ $order['financial_status'] ?? '—' }}</td>
                                <td class="px-4 py-3">{{ $order['fulfillment_status'] ?? '—' }}</td>
                                <td class="px-4 py-3"><time datetime="{{ $order['observed_at']->toIso8601String() }}">{{ $order['observed_at']->copy()->timezone($store->shopTimezone())->format('Y-m-d H:i T') }}</time></td>
                            </tr>
                        @empty
                            <tr><td class="p-6" colspan="4"><x-empty-state :title="__('No saved order observations on this page.')" /></td></tr>
                        @endforelse
                    </x-data-table>
                    <div class="flex flex-wrap gap-2">
                        @if ($result['page'] > 1)
                            <x-button variant="ghost" :href="route('mcp-quick-reports.index', ['report' => $report, 'page' => $result['page'] - 1])">{{ __('Previous page') }}</x-button>
                        @endif
                        @if ($result['has_more'] && $result['page'] < 10000)
                            <x-button variant="ghost" :href="route('mcp-quick-reports.index', ['report' => $report, 'page' => $result['page'] + 1])">{{ __('Next page') }}</x-button>
                        @endif
                    </div>
                @elseif ($report === 'klaviyo-weekly')
                    @include('mcp.klaviyo-weekly-report')
                @elseif ($report === 'stalled-shipments')
                    @include('mcp.stalled-shipments-report')
                @elseif ($report === 'billing-discrepancies')
                    @include('mcp.billing-discrepancies-report')
                @elseif ($report === 'catalog-changes')
                    @include('mcp.catalog-changes-report')
                @elseif ($report === 'orders-needing-attention')
                    @include('mcp.orders-needing-attention-report')
                @elseif ($report === 'return-reconciliation')
                    @include('mcp.return-reconciliation-report')
                @elseif ($report === 'delayed-refreshes')
                    @include('mcp.delayed-refreshes-report')
                @elseif (in_array($report, ['duplicate-shipment-charges', 'voided-labels-without-credit', 'post-push-changes', 'carrier-service-delays', 'klaviyo-report-gaps', 'catalog-market-differences',
                    'packed-awaiting-handoff', 'expensive-shipments', 'refunds-without-receipt', 'klaviyo-flows-needing-review', 'catalog-sale-issues'], true))
                    @include('mcp.follow-up-report')
                @elseif ($report === 'package-evidence')
                    <p class="text-sm">{{ __('Shipment records examined') }} · {{ $result['examined'] }}</p>
                    <x-data-table :headers="['Order', 'Shipment', 'Missing package evidence', 'Details']">
                        @forelse ($result['rows'] as $row)
                            <tr>
                                <td class="px-4 py-3">#{{ $row['order_number'] }}</td>
                                <td class="px-4 py-3">{{ $row['shipment_id'] }}</td>
                                <td class="px-4 py-3">{{ implode(', ', array_map(fn (string $reason) => __(ucfirst(str_replace('_', ' ', $reason))), $row['reasons'])) }}</td>
                                <td class="px-4 py-3">
                                    <ul class="space-y-1">
                                        @foreach ($row['packing_candidates'] as $path)
                                            <li><a class="underline" href="{{ $path }}">{{ __('Packing session') }} {{ $loop->iteration }}</a></li>
                                        @endforeach
                                        @foreach ($row['billing_records'] as $entry)
                                            <li><a class="underline" href="{{ $entry['path'] }}">{{ __('Billing record') }} #{{ $entry['entry_id'] }}</a></li>
                                        @endforeach
                                    </ul>
                                </td>
                            </tr>
                        @empty
                            <tr><td class="p-6" colspan="4"><x-empty-state :title="__('No package evidence gaps on this page.')" /></td></tr>
                        @endforelse
                    </x-data-table>
                    @if ($result['next_before_id'] !== null)
                        <div>
                            <x-button variant="ghost" :href="route('mcp-quick-reports.index', ['report' => $report, 'before_id' => $result['next_before_id']])">{{ __('Next page') }}</x-button>
                        </div>
                    @endif
                @endif

                @if (isset($result['page'], $result['has_more']) && ! in_array($report, ['recent-orders', 'package-evidence'], true))
                    <div class="flex flex-wrap gap-2">
                        @if ($result['page'] > 1)
                            <x-button variant="ghost" :href="route('mcp-quick-reports.index', ['report' => $report, 'page' => $result['page'] - 1])">{{ __('Previous page') }}</x-button>
                        @endif
                        @if ($result['has_more'] && $result['page'] < 10000)
                            <x-button variant="ghost" :href="route('mcp-quick-reports.index', ['report' => $report, 'page' => $result['page'] + 1])">{{ __('Next page') }}</x-button>
                        @endif
                    </div>
                @endif

                @if ($report === 'archive-refresh' || $report === 'briefing')
                    <x-data-table :headers="['Archive profile', 'Status', 'Last successful refresh']">
                        @forelse ($result['profiles'] ?? $result['archive_refresh']['profiles'] as $profile)
                            <tr>
                                <td class="px-4 py-3">{{ __($profile['provider'] === 'shopify_catalog' ? 'Shopify Catalog' : 'Klaviyo') }} · {{ __(ucfirst(str_replace('_', ' ', $profile['tool']))) }}</td>
                                <td class="px-4 py-3">{{ __(ucfirst(str_replace('_', ' ', $profile['status']))) }}</td>
                                <td class="px-4 py-3">{{ $profile['last_success_at'] ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr><td class="p-6" colspan="3"><x-empty-state :title="__('No archive refresh profiles available.')" /></td></tr>
                        @endforelse
                    </x-data-table>
                @endif

                <x-card>
                    <details>
                        <summary class="cursor-pointer font-semibold">{{ __('Full report data') }}</summary>
                        <pre class="mt-4 max-h-96 overflow-auto whitespace-pre-wrap break-words text-sm">{{ json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                    </details>
                </x-card>
            </section>
        @endif
    </div>
@endsection
