@extends('layouts.app')

@section('content')
    <div class="flex flex-col gap-6">
        <x-page-header :title="__('Operations results')" :subtitle="__('Recorded case completions, recurring problems and received claim payments.')"><x-button variant="ghost" :href="route('operational-issues.index')">{{ __('Issue triage') }}</x-button></x-page-header>
        <x-card><form class="flex flex-wrap items-end gap-4" method="GET">
            @foreach (['start_date' => ['From', $start], 'end_date' => ['To', $end]] as $field => [$label, $value])<label>{{ __($label) }}<input class="mt-2 block rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" type="date" name="{{ $field }}" value="{{ $value }}" required></label>@endforeach
            <x-button type="submit">{{ __('Filter') }}</x-button>
        </form></x-card>
        @if ($errors->any())<x-alert tone="error">{{ $errors->first() }}</x-alert>@endif
        <x-alert>{{ __('Case history is measured only from recorded events; older resolutions are not reconstructed.') }} {{ __('History since') }}: {{ $historySince ?? '—' }} UTC. {{ __('Dates use the store timezone.') }}</x-alert>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <x-stat-tile label="Recorded completions" :value="$resolvedCount"><x-slot:sub>{{ __('Distinct cases') }}: {{ $resolvedIssues }}</x-slot:sub></x-stat-tile>
            <x-stat-tile label="Average resolution hours" :value="$averageHours ?? '—'" />
            <x-stat-tile label="Reopened cases" :value="$reopenedCount" />
            <x-stat-tile label="Active cases now" :value="$openCount" />
        </div>
        <x-data-table :headers="['Source tool', 'Recorded completions', 'Reopened cases', 'Average resolution hours']">
            @forelse ($sources as $source)<tr><td class="px-4 py-3">{{ $source->source_tool }}</td><td class="px-4 py-3">{{ $source->resolved_count }}</td><td class="px-4 py-3">{{ $source->reopened_count }}</td><td class="px-4 py-3">{{ $source->average_seconds === null ? '—' : round($source->average_seconds / 3600, 1) }}</td></tr>@empty<tr><td class="p-6" colspan="4"><x-empty-state :title="__('No case completions in this period.')" /></td></tr>@endforelse
        </x-data-table>
        <x-card>
            <h2 class="text-lg font-semibold">{{ __('Shipments and packaging') }}</h2>
            <p class="mt-2 text-sm">{{ __('Shipment coverage counts labels whose latest local check falls in this period.') }}</p>
            <div class="my-4 grid gap-3 sm:grid-cols-3">
                <x-stat-tile label="Locally checked shipments" :value="$localOverview['shipmentChecks']" />
                <x-stat-tile label="Shipment exceptions" :value="$localOverview['shipmentExceptions']">
                    <x-slot:sub>{{ __('Of :count checked shipments', ['count' => $localOverview['shipmentChecks']]) }}</x-slot:sub>
                </x-stat-tile>
                <x-stat-tile label="Measured and declared weight differ" :value="$localOverview['packaging']['different']">
                    <x-slot:sub>{{ __('Of :count linked packages, at least 1 g difference', ['count' => $localOverview['packaging']['compared']]) }}</x-slot:sub>
                </x-stat-tile>
                <x-stat-tile label="Measured and carrier actual weight differ" :value="$localOverview['packaging']['actual_different']">
                    <x-slot:sub>{{ __('Of :count linked packages, at least 1 g difference', ['count' => $localOverview['packaging']['actual_compared']]) }}</x-slot:sub>
                </x-stat-tile>
                <x-stat-tile label="Carrier actual and billable weight differ" :value="$localOverview['packaging']['billable_different']">
                    <x-slot:sub>{{ __('Of :count linked packages, at least 1 g difference', ['count' => $localOverview['packaging']['billable_compared']]) }}</x-slot:sub>
                </x-stat-tile>
            </div>
            <div class="grid gap-4 lg:grid-cols-2">
                <x-data-table :rows="$localOverview['shipmentCarriers']" :columns="['Carrier' => 'carrier', 'Shipment exceptions' => 'total']" empty="No recorded shipment exceptions in this period." />
                <div>
                    <h3 class="font-semibold">{{ __('Active shipment cases') }}</h3>
                    <ul class="mt-2 flex flex-col gap-2">
                        @forelse ($localOverview['shipmentCases'] as $case)
                            <li><a class="underline" href="{{ route('operational-issues.show', $case) }}">{{ $case->reference }} · {{ __($case->title) }}</a></li>
                        @empty
                            <li>{{ __('No matching active cases.') }}</li>
                        @endforelse
                    </ul>
                </div>
            </div>
            <p class="my-4 text-sm">{{ __('Package coverage: :examined of :declared local declarations examined; :compared linked with both weights.', ['examined' => $localOverview['packaging']['examined'], 'declared' => $localOverview['packaging']['declared'], 'compared' => $localOverview['packaging']['compared']]) }}
                @if ($localOverview['packaging']['partial']){{ __('The package review is partial.') }}@endif
            </p>
            <x-data-table :headers="['Order', 'Shipment ID', 'Weight (g)', 'Declared weight (g)', 'Difference (g)']" :rows="$localOverview['packaging']['examples']" empty="No linked package weight discrepancies in the reviewed records.">
                @foreach ($localOverview['packaging']['examples'] as $package)
                    <tr>
                        <td class="px-4 py-3"><a class="underline" href="{{ route('packing.show', $package['measured']['packing_session_id']) }}">{{ $package['order_number'] }}</a></td>
                        <td class="px-4 py-3">{{ $package['shipment_id'] }}</td>
                        <td class="px-4 py-3">{{ $package['measured']['weight_g'] }}</td>
                        <td class="px-4 py-3">{{ $package['declared']['grams'] }}</td>
                        <td class="px-4 py-3">{{ $package['declared_minus_measured_g'] }}</td>
                    </tr>
                @endforeach
            </x-data-table>
        </x-card>

        <x-card>
            <h2 class="text-lg font-semibold">{{ __('Returns and warehouse receipts') }}</h2>
            <div class="my-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <x-stat-tile label="Warehouse receipts" :value="$localOverview['returns']['receipts']" />
                <x-stat-tile label="Receipt reversals" :value="$localOverview['returns']['reversals']" />
                <x-stat-tile label="Receipt discrepancy cases opened" :value="$localOverview['returns']['opened_cases']" />
                <x-stat-tile label="Still active from this period" :value="$localOverview['returns']['active_cases']" />
            </div>
            <p class="mb-3 text-sm">{{ __('The following cases show current local receipts against the last saved Shopify restock check. The list covers up to ten cases opened in this period.') }}</p>
            <p class="mb-3 text-sm">{{ __('Of :count displayed cases, :different still differ and :unverified have unverified physical receipt.', [
                'count' => count($localOverview['returns']['reviewed']), 'different' => $localOverview['returns']['discrepant'], 'unverified' => $localOverview['returns']['unverified'],
            ]) }}</p>
            <x-data-table :headers="['Case', 'Received quantity', 'Restocked', 'Comparison']" :rows="$localOverview['returns']['reviewed']" empty="No receipt discrepancy cases opened in this period.">
                @foreach ($localOverview['returns']['reviewed'] as $review)
                    <tr>
                        <td class="px-4 py-3"><a class="underline" href="{{ route('operational-issues.show', $review['case']) }}">{{ $review['case']->reference }}</a></td>
                        <td class="px-4 py-3">{{ $review['comparison']['warehouse_quantity'] ?? '—' }}</td>
                        <td class="px-4 py-3">{{ $review['comparison']['restocked_quantity'] }}</td>
                        <td class="px-4 py-3">{{ __(match ($review['comparison']['status']) {
                            'matched' => 'Quantities match',
                            'restocked_above_receipts' => 'Restock exceeds recorded receipts',
                            'received_above_restock' => 'Receipts exceed Shopify restock',
                            default => 'Physical receipt unverified',
                        }) }}</td>
                    </tr>
                @endforeach
            </x-data-table>
        </x-card>

        <x-card>
            <h2 class="text-lg font-semibold">{{ __('Archived Klaviyo reports') }}</h2>
            <p class="my-3 text-sm">{{ __('The selected dates filter observation time. Each archived report is shown separately with its own reporting period and settings.') }}</p>
            @if ($localOverview['klaviyo']['partial'])<p class="my-3 text-sm">{{ __('Showing the eight most recent report scopes.') }}</p>@endif
            <div class="flex flex-col gap-4">
                @forelse ($localOverview['klaviyo']['reports'] as $report)
                    <details>
                        <summary class="cursor-pointer font-semibold">{{ $report['tool'] }} · {{ $report['observed_at'] }} · {{ __(':count archived rows', ['count' => $report['row_count']]) }}</summary>
                        @if ($report['context'] !== [])
                            <dl class="my-3 flex flex-wrap gap-4 text-sm">
                                @foreach ($report['context'] as $key => $value)<div><dt class="font-semibold">{{ $key }}</dt><dd>{{ $value }}</dd></div>@endforeach
                            </dl>
                        @endif
                        @if ($report['row_count'] > 10)<p class="my-2 text-sm">{{ __('Showing the first ten rows of this report.') }}</p>@endif
                        <x-data-table :rows="$report['rows']" :columns="[
                            'Campaign or flow' => fn (array $row) => $row['groupings']['campaign_id'] ?? $row['groupings']['flow_id'] ?? '—',
                            'Channel' => fn (array $row) => $row['groupings']['send_channel'] ?? '—',
                            'Delivered' => fn (array $row) => $row['statistics']['delivered'] ?? '—',
                            'Conversions' => fn (array $row) => $row['statistics']['conversions'] ?? '—',
                        ]" />
                    </details>
                @empty
                    <p>{{ $localOverview['klaviyo']['connected'] ? __('No Klaviyo reports were archived in this period.') : __('No current personal Klaviyo authorization for this store.') }}</p>
                @endforelse
            </div>
        </x-card>

        <x-card><h2 class="text-lg font-semibold">{{ __('Received claim payments') }}</h2><p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ __('Recorded payments by receipt date and currency. Requested and approved amounts are excluded.') }}</p>
            <dl class="mt-4 flex flex-wrap gap-6">@forelse ($recovered as $currency => $amount)<div><dt class="text-sm">{{ $currency }}</dt><dd class="text-xl font-semibold">{{ $amount }}</dd></div>@empty<div>{{ __('No received payments in this period.') }}</div>@endforelse</dl>
        </x-card>
    </div>
@endsection
