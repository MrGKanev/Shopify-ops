<?php

namespace App\Integrations\Mcp;

use App\Models\ShipmentMovementObservation;
use App\Models\Store;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class CarrierServiceDelaysTool extends Tool
{
    protected string $description = 'Show median hours from label creation to first carrier scan and from carrier acceptance to confirmed delivery, grouped by carrier and service. Reports separate sample counts from the last 30 days of local checks.';

    public function handle(): Response
    {
        $store = request()->attributes->get('activeStore');
        abort_unless($store instanceof Store, 401);

        return Response::json($this->report($store));
    }

    /** @return array<string,mixed> */
    public function report(Store $store): array
    {
        $now = now('UTC');
        $checks = $store->shipmentMovementObservations()
            ->where('account_fingerprint', ShipmentMovementObservation::accountFingerprint($store))
            ->where('classification', '!=', 'voided')->whereBetween('checked_at', [$now->copy()->subDays(30), $now])
            ->latest('checked_at')->latest('id')->limit(5001)
            ->get(['carrier', 'service_code', 'label_created_at', 'first_scan_at', 'carrier_acceptance_at', 'delivered_at']);
        $groups = [];
        foreach ($checks->take(5000) as $check) {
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
            'examined' => min($checks->count(), 5000),
            'partial' => $checks->count() > 5000,
            'rows' => $rows,
        ];
    }
}
