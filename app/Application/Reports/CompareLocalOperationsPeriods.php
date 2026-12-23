<?php

namespace App\Application\Reports;

use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Compares two completed store-local periods of local shipment, package weight, warehouse receipt and Klaviyo evidence.
 */
class CompareLocalOperationsPeriods
{
    public function __construct(private readonly LocalOperationsRollups $rollups, private readonly CompareLocalKlaviyoPeriods $klaviyo) {}

    /** @return array<string,mixed> */
    public function handle(
        Store $store,
        User $operator,
        Carbon $start,
        Carbon $end,
        Carbon $previousStart,
        Carbon $previousEnd,
    ): array {
        $days = (int) $start->diffInDays($end) + 1;
        $current = $this->rollups->window($store, $start, $end);
        $previous = $this->rollups->window($store, $previousStart, $previousEnd);
        $rates = [];
        foreach ([
            'shipment_exceptions' => 'shipment_checks',
            'weight_different' => 'weight_compared',
            'carrier_actual_different' => 'carrier_actual_compared',
            'carrier_billable_different' => 'carrier_billable_compared',
        ] as $numerator => $denominator) {
            $currentRate = $this->rate($current['totals'][$numerator], $current['totals'][$denominator]);
            $previousRate = $this->rate($previous['totals'][$numerator], $previous['totals'][$denominator]);
            $coverageComplete = $current['materialized_days'] === $days && $previous['materialized_days'] === $days
                && ($denominator === 'shipment_checks'
                    ? ($current['days_with_local_shipment_checks'] === $days && $previous['days_with_local_shipment_checks'] === $days)
                    : ($current['partial_weight_days'] === 0 && $previous['partial_weight_days'] === 0));
            $rates[$numerator] = [
                'current' => $currentRate,
                'previous' => $previousRate,
                'change_percentage_points' => $coverageComplete && $currentRate['fraction'] !== null && $previousRate['fraction'] !== null
                    ? round(100 * ($currentRate['fraction'] - $previousRate['fraction']), 3) : null,
            ];
        }
        $countChanges = [];
        foreach (['receipts', 'reversals', 'return_cases_opened'] as $metric) {
            $countChanges[$metric] = $current['materialized_days'] === $days && $previous['materialized_days'] === $days
                ? $current['totals'][$metric] - $previous['totals'][$metric] : null;
        }

        return [
            'timezone' => $store->shopTimezone(), 'source_coverage' => 'local_records_only',
            'shipment_count_unit' => 'shipment_label_days',
            'current' => $current, 'previous' => $previous, 'rates' => $rates, 'return_count_changes' => $countChanges,
            'klaviyo' => $this->klaviyo->handle($store, $operator, $start, $end, $previousStart, $previousEnd),
        ];
    }

    /** @return array{count:int, denominator:int, fraction:float|null} */
    private function rate(int $count, int $denominator): array
    {
        return ['count' => $count, 'denominator' => $denominator, 'fraction' => $denominator === 0 ? null : $count / $denominator];
    }
}
