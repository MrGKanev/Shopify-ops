<?php

namespace App\Application\Reports;

use App\Enums\ReportRunStatus;
use App\Models\ShipmentMovementObservation;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use App\Models\WarehouseReceipt;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class LocalOperationsRollups
{
    private const COUNT_FIELDS = [
        'shipment_checks', 'shipment_exceptions', 'weight_declared', 'weight_examined',
        'weight_compared', 'weight_different', 'carrier_actual_compared', 'carrier_actual_different',
        'carrier_billable_compared', 'carrier_billable_different', 'receipts', 'reversals', 'return_cases_opened',
    ];

    public function __construct(private readonly LocalOperationsOverview $overview) {}

    public function refresh(Store $store, Carbon $day): void
    {
        $timezone = $store->shopTimezone();
        $date = $day->toDateString();
        $from = Carbon::parse($date, $timezone)->startOfDay();
        $until = $from->copy()->addDay()->utc();
        $from->utc();
        $movementAccount = ShipmentMovementObservation::accountFingerprint($store);
        $deliveries = ShipmentMovementObservation::query()->where('store_id', $store->id)
            ->where('account_fingerprint', $movementAccount)
            ->where('delivered_at', '>=', $from)->where('delivered_at', '<', $until)
            ->select('carrier')->selectRaw('count(*) as total')->groupBy('carrier')->orderBy('carrier')->toBase()->get()
            ->map(fn (object $row): array => ['carrier' => $row->carrier, 'count' => (int) $row->total]);
        $shipmentStatuses = DB::table('shipment_daily_checks as checks')
            ->leftJoin('shipment_movement_observations as observations', function ($join): void {
                $join->on('observations.store_id', '=', 'checks.store_id')
                    ->on('observations.account_fingerprint', '=', 'checks.account_fingerprint')
                    ->on('observations.identity', '=', 'checks.identity');
            })
            ->where('checks.store_id', $store->id)->where('checks.timezone', $timezone)
            ->where('checks.account_fingerprint', $movementAccount)->where('checks.day', $date)
            ->select('observations.carrier', 'checks.classification')->selectRaw('count(*) as total')
            ->groupBy('observations.carrier', 'checks.classification')
            ->orderBy('observations.carrier')->orderBy('checks.classification')->get()
            ->map(fn (object $row): array => ['carrier' => $row->carrier, 'status' => $row->classification, 'count' => (int) $row->total]);
        $slaRun = $store->reportRuns()->where('tool', 'fulfillment_sla')->where('status', ReportRunStatus::Completed)
            ->where('finished_at', '>=', $from)->where('finished_at', '<', $until)
            ->latest('finished_at')->latest('id')->first();
        $sla = $slaRun?->result();
        $threshold = $sla?->params['threshold'] ?? null;
        $weights = $this->overview->packaging($store, $from, $until, firstObserved: true);
        $receipts = WarehouseReceipt::query()->where('store_id', $store->id)->where('created_at', '>=', $from)->where('created_at', '<', $until);
        $metrics = [
            'shipment_checks' => $shipmentStatuses->sum('count'),
            'shipment_exceptions' => $shipmentStatuses->whereIn('status', LocalOperationsOverview::SHIPMENT_EXCEPTIONS)->sum('count'),
            'shipment_statuses' => $shipmentStatuses->all(),
            'observed_deliveries' => $deliveries->all(),
            'fulfillment_sla' => $sla !== null && is_int($threshold) ? [
                'threshold_days' => $threshold,
                'cohort_start' => $slaRun->start_date?->toDateString(),
                'cohort_end' => $slaRun->end_date?->toDateString(),
                'orders_scanned' => $sla->scanned,
                'orders_at_or_over_threshold' => count($sla->rows),
                'truncated' => $sla->truncated,
            ] : null,
            'weight_declared' => $weights['declared'], 'weight_examined' => $weights['examined'],
            'weight_compared' => $weights['compared'], 'weight_different' => $weights['different'],
            'carrier_actual_compared' => $weights['actual_compared'], 'carrier_actual_different' => $weights['actual_different'],
            'carrier_billable_compared' => $weights['billable_compared'], 'carrier_billable_different' => $weights['billable_different'],
            'weight_partial' => $weights['partial'],
            'weight_evidence_gap_counts' => $weights['evidence_gap_counts'],
            'receipts' => (clone $receipts)->whereNull('reverses_id')->count(),
            'reversals' => $receipts->whereNotNull('reverses_id')->count(),
            'return_cases_opened' => $store->operationalIssues()->where('source_tool', 'warehouse_receipt_comparison')
                ->where('first_seen_at', '>=', $from)->where('first_seen_at', '<', $until)->count(),
        ];

        DB::table('local_operations_daily_rollups')->upsert([[
            'store_id' => $store->id, 'account_fingerprint' => ShippingBillingEntry::accountFingerprint($store), 'timezone' => $timezone,
            'day' => $date, 'metrics' => json_encode($metrics, JSON_THROW_ON_ERROR), 'calculated_at' => now(),
        ]], ['store_id', 'account_fingerprint', 'timezone', 'day'], ['metrics', 'calculated_at']);
    }

    /** @return array<string,mixed> */
    public function window(Store $store, Carbon $from, Carbon $through): array
    {
        $rows = DB::table('local_operations_daily_rollups')->where('store_id', $store->id)
            ->where('account_fingerprint', ShippingBillingEntry::accountFingerprint($store))->where('timezone', $store->shopTimezone())
            ->whereBetween('day', [$from->toDateString(), $through->toDateString()])->orderBy('day')->get();
        $totals = array_fill_keys(self::COUNT_FIELDS, 0);
        $days = [];
        $partial = 0;
        $evidenceGaps = [];
        $daysWithGapBreakdown = 0;
        $daysWithChecks = 0;
        foreach ($rows as $record) {
            $metrics = json_decode($record->metrics, true, flags: JSON_THROW_ON_ERROR);
            foreach (Arr::only($metrics, self::COUNT_FIELDS) as $key => $value) {
                $totals[$key] += $value;
            }
            if (isset($metrics['weight_evidence_gap_counts'])) {
                $daysWithGapBreakdown++;
                foreach ($metrics['weight_evidence_gap_counts'] as $reason => $count) {
                    $evidenceGaps[$reason] = ($evidenceGaps[$reason] ?? 0) + $count;
                }
            }
            $partial += (int) $metrics['weight_partial'];
            $daysWithChecks += (int) ($metrics['shipment_checks'] > 0);
            $days[] = ['day' => $record->day, 'calculated_at' => $record->calculated_at, ...$metrics];
        }

        arsort($evidenceGaps);

        $daily = collect($days)->keyBy('day');
        $weeks = [];
        for ($day = $from->copy(); $day->lte($through); $day->addDay()) {
            $week = $day->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
            $weeks[$week] ??= [
                'week_start' => $week, 'days_in_window' => 0, 'materialized_days' => 0,
                'days_with_local_shipment_checks' => 0, 'days_with_delivery_breakdown' => 0,
                'shipment_checks' => 0, 'shipment_exceptions' => 0, 'observed_deliveries' => 0,
            ];
            $weeks[$week]['days_in_window']++;
            $record = $daily->get($day->toDateString());
            if ($record === null) {
                continue;
            }

            $weeks[$week]['materialized_days']++;
            $weeks[$week]['days_with_local_shipment_checks'] += (int) ($record['shipment_checks'] > 0);
            $weeks[$week]['shipment_checks'] += $record['shipment_checks'];
            $weeks[$week]['shipment_exceptions'] += $record['shipment_exceptions'];
            if (isset($record['observed_deliveries'])) {
                $weeks[$week]['days_with_delivery_breakdown']++;
                $weeks[$week]['observed_deliveries'] += array_sum(array_column($record['observed_deliveries'], 'count'));
            }
        }

        return [
            'start' => $from->toDateString(), 'end' => $through->toDateString(),
            'calendar_days' => (int) $from->diffInDays($through) + 1,
            'materialized_days' => count($days), 'days_with_local_shipment_checks' => $daysWithChecks, 'partial_weight_days' => $partial,
            'totals' => $totals, 'daily' => $days, 'weekly_shipments' => array_values($weeks),
            'weight_evidence_gap_counts' => (object) $evidenceGaps, 'days_with_weight_gap_breakdown' => $daysWithGapBreakdown,
        ];
    }
}
