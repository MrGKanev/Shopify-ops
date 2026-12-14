<?php

namespace App\Application\Reports;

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
        $checked = DB::table('shipment_daily_checks')->where('store_id', $store->id)->where('timezone', $timezone)
            ->where('account_fingerprint', ShipmentMovementObservation::accountFingerprint($store))->where('day', $date);
        $weights = $this->overview->packaging($store, $from, $until, firstObserved: true);
        $receipts = WarehouseReceipt::query()->where('store_id', $store->id)->where('created_at', '>=', $from)->where('created_at', '<', $until);
        $metrics = [
            'shipment_checks' => (clone $checked)->count(),
            'shipment_exceptions' => $checked->whereIn('classification', LocalOperationsOverview::SHIPMENT_EXCEPTIONS)->count(),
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

        return [
            'start' => $from->toDateString(), 'end' => $through->toDateString(),
            'calendar_days' => (int) $from->diffInDays($through) + 1,
            'materialized_days' => count($days), 'days_with_local_shipment_checks' => $daysWithChecks, 'partial_weight_days' => $partial,
            'totals' => $totals, 'daily' => $days,
            'weight_evidence_gap_counts' => (object) $evidenceGaps, 'days_with_weight_gap_breakdown' => $daysWithGapBreakdown,
        ];
    }
}
