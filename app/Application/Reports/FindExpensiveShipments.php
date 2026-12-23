<?php

namespace App\Application\Reports;

use App\Domain\Reports\ShippingCostCohortAnalyzer;
use App\Domain\Reports\WeightUnitConverter;
use App\Models\ShipmentMovementObservation;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Brick\Math\BigDecimal;

/**
 * Flags label charges from the last 30 store-local days whose net cost is well above comparable peer shipments.
 */
class FindExpensiveShipments
{
    private const int CHARGE_LIMIT = 1000;

    private const int ROW_LIMIT = 100;

    public function __construct(
        private readonly ShippingBillingCosts $billing,
        private readonly WeightUnitConverter $weights,
        private readonly ShippingCostCohortAnalyzer $cohorts,
    ) {}

    /** @return array<string,mixed> */
    public function handle(Store $store): array
    {
        $end = today($store->shopTimezone());
        $start = $end->copy()->subDays(29);
        $charges = $store->shippingBillingEntries()->forStoreAccount($store)->labelCharges()
            ->postedBetween($start->toDateString(), $end->toDateString())
            ->latest('posted_at')->latest('id')->limit(self::CHARGE_LIMIT + 1)->get();
        $examined = $charges->take(self::CHARGE_LIMIT);
        $ids = array_values($examined->map(fn (ShippingBillingEntry $charge): string => $charge->shipment_id)->unique()->all());
        $labels = $store->shipmentMovementObservations()->forStoreAccount($store)
            ->whereIn('shipment_id', $ids)->get()->groupBy('shipment_id');
        $data = $this->billing->forShipments($store, $ids, $end->toDateString());
        $groups = collect($data['groups'])->groupBy('shipment_id');
        $cohorts = [];
        foreach ($examined as $charge) {
            $group = $groups->get($charge->shipment_id);
            $summary = $group?->count() === 1 ? $group->first() : null;
            $shipment = $labels->get($charge->shipment_id);
            $label = $shipment?->count() === 1 ? $shipment->first() : null;
            $grams = $this->weights->grams($charge->weight_evidence['billable_weight'] ?? null, $charge->weight_evidence['billable_weight_unit'] ?? null);
            if ($data['truncated'] || $summary === null || $summary['billed_cost'] === null || $label === null || ! $this->comparable($charge, $label) || $grams === null || $grams <= 0) {
                continue;
            }

            $band = $this->cohorts->weightBand($grams);
            $key = serialize([$charge->source_account, $charge->currency, $label->carrier, $charge->service, $label->destination_country, $band]);
            $cohorts[$key][] = ['cost' => BigDecimal::of($summary['billed_cost']), 'sample' => [$charge, $label, $band]];
        }

        $rows = [];
        foreach ($this->cohorts->outliers($cohorts) as ['sample' => [$charge, $label, $band], 'cost' => $net, 'peer_median' => $median, 'peer_count' => $count]) {
            $posted = $charge->posted_at->toDateString();
            $rows[] = [
                'order_number' => $charge->order_number, 'shipment_id' => $charge->shipment_id, 'carrier' => $label->carrier,
                'service' => $charge->service, 'destination_country' => $label->destination_country, 'weight_band_start_g' => $band,
                'currency' => $charge->currency, 'net_cost' => (string) $net, 'peer_median' => (string) $median,
                'above_median' => (string) $net->minus($median), 'peer_count' => $count,
                'path' => route('shipping-billing.index', ['entry_id' => $charge->id, 'start_date' => $posted, 'end_date' => $posted], absolute: false),
            ];
        }

        return [
            'window' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'timezone' => $store->shopTimezone()],
            'examined' => $examined->count(), 'cohort_samples' => array_sum(array_map(count(...), $cohorts)),
            'partial' => $data['truncated'] || $charges->count() > self::CHARGE_LIMIT || count($rows) > self::ROW_LIMIT,
            'rows' => array_slice($rows, 0, self::ROW_LIMIT),
        ];
    }

    /** The charge and the locally observed label describe the same active, routable shipment. */
    private function comparable(ShippingBillingEntry $charge, ShipmentMovementObservation $label): bool
    {
        return $label->classification !== 'voided' && $label->destination_country !== null && $charge->carrier !== null
            && $charge->service !== null && $charge->tracking_number !== null && $charge->tracking_number === $label->tracking_number
            && ltrim($label->order_number, '#') === $charge->order_number && strcasecmp($charge->carrier, $label->carrier) === 0;
    }
}
