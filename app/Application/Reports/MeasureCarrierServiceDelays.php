<?php

namespace App\Application\Reports;

use App\Models\Store;

/**
 * Median label-to-first-scan and acceptance-to-delivery hours per carrier and service over the last 30 days of local checks.
 */
class MeasureCarrierServiceDelays
{
    private const int CHECK_LIMIT = 5000;

    /** @return array<string,mixed> */
    public function handle(Store $store): array
    {
        $now = now('UTC');
        $checks = $store->shipmentMovementObservations()->forStoreAccount($store)
            ->where('classification', '!=', 'voided')->whereBetween('checked_at', [$now->copy()->subDays(30), $now])
            ->latest('checked_at')->latest('id')->limit(self::CHECK_LIMIT + 1)
            ->get(['carrier', 'service_code', 'label_created_at', 'first_scan_at', 'carrier_acceptance_at', 'delivered_at']);
        $groups = [];
        foreach ($checks->take(self::CHECK_LIMIT) as $check) {
            $key = $check->carrier.'|'.$check->service_code;
            $groups[$key] ??= ['carrier' => $check->carrier, 'service_code' => $check->service_code, 'checks' => 0, 'scan' => [], 'delivery' => []];
            $groups[$key]['checks']++;
            if ($check->label_created_at !== null && $check->first_scan_at !== null && $check->first_scan_at->gte($check->label_created_at)) {
                $groups[$key]['scan'][] = $check->label_created_at->diffInHours($check->first_scan_at);
            }
            if ($check->carrier_acceptance_at !== null && $check->delivered_at !== null && $check->delivered_at->gte($check->carrier_acceptance_at)) {
                $groups[$key]['delivery'][] = $check->carrier_acceptance_at->diffInHours($check->delivered_at);
            }
        }
        $rows = [];
        foreach ($groups as $group) {
            $scan = collect($group['scan'])->median();
            $delivery = collect($group['delivery'])->median();
            $rows[] = [
                'carrier' => $group['carrier'], 'service_code' => $group['service_code'], 'checks' => $group['checks'],
                'scan_samples' => count($group['scan']), 'median_scan_hours' => $scan === null ? null : round($scan, 2),
                'delivery_samples' => count($group['delivery']), 'median_delivery_hours' => $delivery === null ? null : round($delivery, 2),
            ];
        }
        usort($rows, fn (array $a, array $b): int => [$b['checks'], $a['carrier'], $a['service_code']] <=> [$a['checks'], $b['carrier'], $b['service_code']]);

        return [
            'source_coverage' => 'local_shipment_timing_observations',
            'examined' => min($checks->count(), self::CHECK_LIMIT),
            'partial' => $checks->count() > self::CHECK_LIMIT,
            'rows' => $rows,
        ];
    }
}
