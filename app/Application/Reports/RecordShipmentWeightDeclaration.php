<?php

namespace App\Application\Reports;

use App\Domain\Reports\CustomsReadinessAnalyzer;
use App\Models\PackageMeasurement;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Support\Facades\DB;

class RecordShipmentWeightDeclaration
{
    public function __construct(private readonly CustomsReadinessAnalyzer $weights) {}

    /** @param array<string,mixed> $shipment */
    public function handle(Store $store, string $orderNumber, string $orderId, array $shipment): void
    {
        $value = data_get($shipment, 'weight.value');
        $unit = data_get($shipment, 'weight.units');
        $weight = $this->weights->grams($value, $unit) === null ? null : ['value' => $value, 'unit' => $unit];
        $count = filter_var($shipment['packageCount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        $tracking = $shipment['trackingNumber'] ?? null;
        $carrier = $shipment['carrierCode'] ?? null;

        DB::table('shipment_weight_declarations')->upsert([[
            'store_id' => $store->id,
            'account_fingerprint' => ShippingBillingEntry::accountFingerprint($store),
            'shipment_id' => (string) $shipment['shipmentId'],
            'order_id' => $orderId,
            'order_number' => ltrim($orderNumber, '#'),
            'label_tracking_hash' => is_string($tracking) ? PackageMeasurement::trackingHash($tracking) : null,
            'carrier' => is_string($carrier) ? substr($carrier, 0, 80) : null,
            'weight' => $weight === null ? null : json_encode($weight, JSON_THROW_ON_ERROR),
            'package_count' => $count === false ? null : $count,
            'first_observed_at' => now(),
            'observed_at' => now(),
        ]], ['store_id', 'account_fingerprint', 'shipment_id'], [
            'order_id', 'order_number', 'label_tracking_hash', 'carrier', 'weight', 'package_count', 'observed_at',
        ]);
    }
}
