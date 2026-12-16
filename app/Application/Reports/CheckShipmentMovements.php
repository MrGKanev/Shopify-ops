<?php

namespace App\Application\Reports;

use App\Application\Operations\RaiseOperationalIssue;
use App\Domain\Reports\ShipmentMovementAnalyzer;
use App\Integrations\Exceptions\UnexpectedResponse;
use App\Integrations\ShipStation\ShipStationTrackingClient;
use App\Models\ShipmentMovementObservation;
use App\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class CheckShipmentMovements
{
    public function __construct(private readonly ShipStationTrackingClient $tracking, private readonly ShipmentMovementAnalyzer $analyzer, private readonly RaiseOperationalIssue $issues) {}

    /**
     * @param  list<array<string, mixed>>  $shipments  Store ownership must be confirmed against the parent order before calling.
     * @return ReportResult<array<string, mixed>>
     */
    public function handle(Store $store, array $shipments, int $acceptanceHours, int $staleHours, bool $requireVerifiedAccess = false): ReportResult
    {
        $labels = [];
        foreach ($shipments as $shipment) {
            $id = (string) ($shipment['shipmentId'] ?? '');
            if (! ctype_digit($id) || (int) $id < 1 || ! is_string($shipment['orderNumber'] ?? null) || trim($shipment['orderNumber']) === '' || (isset($labels[$id]) && $labels[$id] !== $shipment)) {
                throw new UnexpectedResponse('Shipment identity could not be confirmed.');
            }
            $labels[$id] = $shipment;
        }
        if (count($labels) > 10) {
            throw new UnexpectedResponse('Movement checks support at most ten labels per order.');
        }
        $observations = [];
        $active = [];
        $trackingNumbers = [];
        $voided = [];
        foreach ($labels as $id => $shipment) {
            $carrier = $shipment['carrierCode'] ?? null;
            $number = $shipment['trackingNumber'] ?? null;
            if (! empty($shipment['voidDate']) || ($shipment['voided'] ?? false) === true) {
                if (is_string($carrier) && $carrier !== '' && is_string($number) && $number !== '') {
                    $voided[ShipmentMovementObservation::shipmentIdentity($store, $shipment)] = $shipment;
                }

                continue;
            }
            if (! is_string($carrier) || ! preg_match('/^[a-z0-9_]+$/D', $carrier) || ! is_string($number) || trim($number) === '' || mb_strlen($number) > 255) {
                throw new UnexpectedResponse('A shipment carrier and tracking number are required.');
            }
            $trackingIdentity = $carrier.'|'.$number;
            if (isset($trackingNumbers[$trackingIdentity])) {
                throw new UnexpectedResponse('A tracking number is assigned to multiple active labels.');
            }
            $trackingNumbers[$trackingIdentity] = true;
            $active[] = $shipment;
        }
        foreach ($active as $shipment) {
            $observations[] = ['shipment' => $shipment, 'tracking' => $this->tracking->track($store, $shipment['carrierCode'], $shipment['trackingNumber'], $requireVerifiedAccess)];
        }
        $capturedAt = CarbonImmutable::now('UTC');
        $rows = [];
        foreach ($observations as $observation) {
            $shipment = $observation['shipment'];
            $analysis = $this->analyzer->analyze($observation['tracking'], is_string($shipment['createDate'] ?? null) ? $shipment['createDate'] : null, $acceptanceHours, $staleHours, $capturedAt);
            $identity = ShipmentMovementObservation::shipmentIdentity($store, $shipment);
            $warehouse = $shipment['warehouseId'] ?? data_get($shipment, 'advancedOptions.warehouseId');
            $country = data_get($shipment, 'shipTo.country');
            $rows[] = [...$analysis, 'identity' => $identity, 'fingerprint' => RaiseOperationalIssue::fingerprint('shipment_movement', $identity), 'shipment_id' => (string) $shipment['shipmentId'], 'order_number' => $shipment['orderNumber'], 'tracking_number' => $shipment['trackingNumber'], 'carrier' => $shipment['carrierCode'], 'service_code' => $shipment['serviceCode'] ?? null,
                'warehouse_id' => is_scalar($warehouse) && preg_match('/\A[1-9][0-9]{0,31}\z/', (string) $warehouse) === 1 ? (string) $warehouse : null,
                'destination_country' => is_string($country) && preg_match('/\A[A-Z]{2}\z/', $country) === 1 ? $country : null,
                'source_status' => $observation['tracking']['status_code'], 'captured_at' => $capturedAt->toIso8601String(), 'acceptance_hours' => $acceptanceHours, 'stale_hours' => $staleHours];
        }
        usort($rows, fn (array $a, array $b): int => $a['identity'] <=> $b['identity']);
        DB::transaction(function () use ($store, $rows, $voided, $capturedAt): void {
            foreach ($voided as $identity => $shipment) {
                $store->shipmentMovementObservations()->firstOrCreate(['identity' => $identity], [
                    'account_fingerprint' => ShipmentMovementObservation::accountFingerprint($store),
                    'shipment_id' => (string) $shipment['shipmentId'], 'order_number' => $shipment['orderNumber'],
                    'carrier' => $shipment['carrierCode'], 'tracking_number' => $shipment['trackingNumber'],
                    'classification' => 'voided', 'checked_at' => $capturedAt,
                ]);
                $store->shipmentMovementObservations()->where('identity', $identity)->where('classification', '!=', 'voided')
                    ->where('checked_at', '<=', $capturedAt)->update(['classification' => 'voided', 'checked_at' => $capturedAt]);
                $fingerprint = RaiseOperationalIssue::fingerprint('shipment_movement', $identity);
                $issue = $store->operationalIssues()->where('source_tool', 'shipment_movement')->where('fingerprint', $fingerprint)->first();
                if ($issue !== null) {
                    $this->issues->resolve($issue);
                }
            }
            foreach ($rows as $row) {
                $observation = $store->shipmentMovementObservations()->firstOrCreate(['identity' => $row['identity']], ['account_fingerprint' => ShipmentMovementObservation::accountFingerprint($store), 'shipment_id' => $row['shipment_id'], 'order_number' => $row['order_number'], 'carrier' => $row['carrier'], 'tracking_number' => $row['tracking_number'], 'classification' => $row['classification'], 'checked_at' => $row['captured_at']]);
                $isFirstObservation = $observation->wasRecentlyCreated;
                $observation = $store->shipmentMovementObservations()->whereKey($observation->id)->lockForUpdate()->firstOrFail();
                if ($observation->classification === 'voided' || $observation->checked_at->gt(CarbonImmutable::parse($row['captured_at']))) {
                    continue;
                }
                $progress = $row['last_progress_at'] === null ? null : CarbonImmutable::parse($row['last_progress_at'])->utc();
                if ($progress !== null && $observation->last_progress_at !== null && $progress->lt($observation->last_progress_at)) {
                    continue;
                }
                $previousClassification = $isFirstObservation ? null : $observation->classification;
                $acceptance = $row['carrier_acceptance_at'] === null ? null : CarbonImmutable::parse($row['carrier_acceptance_at'])->utc();
                if ($acceptance !== null && ($observation->carrier_acceptance_at === null || $acceptance->lt($observation->carrier_acceptance_at))) {
                    $observation->carrier_acceptance_at = $acceptance;
                }
                $service = $row['service_code'];
                if (is_string($service) && $service !== '') {
                    $observation->service_code = mb_substr($service, 0, 100);
                }
                foreach (['warehouse_id', 'destination_country'] as $field) {
                    if ($row[$field] !== null) {
                        $observation->setAttribute($field, $row[$field]);
                    }
                }
                foreach (['label_created_at', 'first_scan_at', 'delivered_at'] as $field) {
                    if ($row[$field] !== null) {
                        $observed = CarbonImmutable::parse($row[$field])->utc();
                        $previous = $observation->getAttribute($field);
                        if ($previous === null || $observed->lt($previous)) {
                            $observation->setAttribute($field, $observed);
                        }
                    }
                }
                $observation->fill(['classification' => $row['classification'], 'checked_at' => $row['captured_at']]);
                if ($progress !== null && $row['classification'] !== 'movement_unknown') {
                    $observation->last_progress_at = $progress;
                }
                $observation->save();
                $checked = CarbonImmutable::parse($row['captured_at'])->utc();
                DB::table('shipment_daily_checks')->upsert([[
                    'store_id' => $store->id,
                    'account_fingerprint' => $observation->account_fingerprint,
                    'identity' => $row['identity'],
                    'day' => $checked->setTimezone($store->shopTimezone())->toDateString(),
                    'timezone' => $store->shopTimezone(),
                    'classification' => $row['classification'],
                    'checked_at' => $checked,
                ]], ['store_id', 'account_fingerprint', 'timezone', 'day', 'identity'], ['classification', 'checked_at']);
                if ($previousClassification !== $row['classification']) {
                    DB::table('shipment_movement_transitions')->insert([
                        'store_id' => $store->id,
                        'account_fingerprint' => $observation->account_fingerprint,
                        'case_fingerprint' => $row['fingerprint'],
                        'shipment_id' => $row['shipment_id'],
                        'order_number' => $row['order_number'],
                        'previous_classification' => $previousClassification,
                        'classification' => $row['classification'],
                        'observed_at' => CarbonImmutable::parse($row['captured_at'])->utc(),
                    ]);
                }
                if ($row['actionable']) {
                    $this->issues->handle($store, ['source_tool' => 'shipment_movement', 'fingerprint' => $row['fingerprint'], 'reference' => $row['order_number'], 'title' => 'Shipment movement needs review', 'priority' => in_array($row['classification'], ['carrier_exception', 'delivery_attempt'], true) ? 'high' : 'normal', 'payload' => $row], reopenIgnored: false, countOncePerDay: true);
                } elseif ($row['resolves']) {
                    $issue = $store->operationalIssues()->where('source_tool', 'shipment_movement')->where('fingerprint', $row['fingerprint'])->first();
                    if ($issue !== null) {
                        $this->issues->resolve($issue);
                    }
                }
            }
        });

        return new ReportResult(rows: $rows, scanned: count($labels), params: compact('acceptanceHours', 'staleHours'), meta: ['captured_at' => $capturedAt->toIso8601String(), 'exceptions' => count(array_filter($rows, fn (array $row): bool => $row['actionable']))]);
    }
}
