<?php

namespace App\Application\Reports;

use App\Application\Operations\RaiseOperationalIssue;
use App\Enums\IssueStatus;
use App\Models\ShipmentMovementObservation;
use App\Models\Store;

/**
 * Shipments whose latest local check in the last seven store-local days shows no carrier acceptance or no recent movement.
 */
class FindStalledShipments
{
    /** @return array<string,mixed> */
    public function handle(Store $store, int $page = 1): array
    {
        $timezone = $store->shopTimezone();
        $end = today($timezone);
        $start = $end->copy()->subDays(6);
        $checks = $store->shipmentMovementObservations()->forStoreAccount($store)
            ->where('checked_at', '>=', $start->copy()->utc())
            ->where('checked_at', '<', $end->copy()->addDay()->utc());
        $stalled = (clone $checks)->whereIn('classification', ['no_acceptance_record', 'no_recent_progress'])
            ->latest('checked_at')->latest('id')
            ->simplePaginate(25, ['id', 'identity', 'order_number', 'shipment_id', 'carrier', 'classification', 'checked_at',
                'carrier_acceptance_at', 'last_progress_at'], page: $page);
        $fingerprints = $stalled->getCollection()->mapWithKeys(fn (ShipmentMovementObservation $row): array => [
            $row->id => RaiseOperationalIssue::fingerprint('shipment_movement', $row->identity),
        ]);
        $cases = $store->operationalIssues()->where('source_tool', 'shipment_movement')
            ->whereIn('status', IssueStatus::active())->whereIn('fingerprint', $fingerprints->values())
            ->pluck('id', 'fingerprint');

        return [
            'window' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'timezone' => $timezone],
            'source_coverage' => 'latest_local_shipment_checks',
            'shipments_checked' => (clone $checks)->count(),
            'latest_check_at' => $checks->max('checked_at'),
            'rows' => $stalled->getCollection()->map(function (ShipmentMovementObservation $row) use ($fingerprints, $cases): array {
                $caseId = $cases->get($fingerprints->get($row->id));

                return [
                    ...$row->only(['order_number', 'shipment_id', 'carrier', 'classification', 'checked_at', 'carrier_acceptance_at', 'last_progress_at']),
                    'case_path' => $caseId === null ? null : route('operational-issues.show', $caseId, absolute: false),
                ];
            })->all(),
            'page' => $page,
            'has_more' => $stalled->hasMorePages(),
        ];
    }
}
