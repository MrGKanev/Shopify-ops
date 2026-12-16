<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\ShippingBillingCosts;
use App\Domain\Reports\CustomsReadinessAnalyzer;
use App\Models\ShipmentMovementObservation;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ExpensiveShipmentsTool extends Tool
{
    protected string $description = 'Flag imported net shipment costs at least 50% above the median of at least five other shipments. Peers share carrier, service, destination country, currency, billing source and a 500 g billable weight band. Covers the last 30 days of posted label charges.';

    public function __construct(private readonly ShippingBillingCosts $billing, private readonly CustomsReadinessAnalyzer $weights) {}

    public function handle(): Response
    {
        $store = request()->attributes->get('activeStore');
        abort_unless($store instanceof Store, 401);

        return Response::json($this->report($store));
    }

    /** @return array<string,mixed> */
    public function report(Store $store): array
    {
        $end = today($store->shopTimezone());
        $start = $end->copy()->subDays(29);
        $charges = $store->shippingBillingEntries()->where('account_fingerprint', ShippingBillingEntry::accountFingerprint($store))
            ->where('excluded', false)->where('type', 'label_charge')
            ->where('posted_at', '>=', $start->toDateString())->where('posted_at', '<', $end->copy()->addDay()->toDateString())
            ->latest('posted_at')->latest('id')->limit(1001)->get();
        $ids = array_values($charges->take(1000)->map(fn (ShippingBillingEntry $charge): string => $charge->shipment_id)->unique()->all());
        $labels = $store->shipmentMovementObservations()->where('account_fingerprint', ShipmentMovementObservation::accountFingerprint($store))
            ->whereIn('shipment_id', $ids)->get()->groupBy('shipment_id');
        $data = $this->billing->forShipments($store, $ids, $end->toDateString());
        $groups = collect($data['groups'])->groupBy('shipment_id');
        $cohorts = [];
        foreach ($charges->take(1000) as $charge) {
            $group = $groups->get($charge->shipment_id);
            $summary = $group?->count() === 1 ? $group->first() : null;
            $shipment = $labels->get($charge->shipment_id);
            $label = $shipment?->count() === 1 ? $shipment->first() : null;
            $grams = $this->weights->grams($charge->weight_evidence['billable_weight'] ?? null, $charge->weight_evidence['billable_weight_unit'] ?? null);
            if ($data['truncated'] || $summary === null || $summary['billed_cost'] === null || $label === null || $label->classification === 'voided'
                || $label->destination_country === null || $charge->carrier === null || $charge->service === null || $charge->tracking_number === null
                || $charge->tracking_number !== $label->tracking_number || ltrim($label->order_number, '#') !== $charge->order_number
                || strcasecmp($charge->carrier, $label->carrier) !== 0 || $grams === null || $grams <= 0) {
                continue;
            }

            $bucket = (int) floor($grams / 500) * 500;
            $key = serialize([$charge->source_account, $charge->currency, $label->carrier, $charge->service, $label->destination_country, $bucket]);
            $cohorts[$key][] = [$charge, $label, BigDecimal::of($summary['billed_cost']), $bucket];
        }

        $rows = [];
        foreach ($cohorts as $cohort) {
            if (count($cohort) < 6) {
                continue;
            }

            usort($cohort, fn (array $a, array $b): int => $a[2]->compareTo($b[2]));
            foreach ($cohort as $index => [$charge, $label, $net, $bucket]) {
                $count = count($cohort) - 1;
                $middle = intdiv($count, 2);
                $upper = $cohort[$middle + (int) ($index <= $middle)][2];
                $lower = $cohort[$middle - 1 + (int) ($index < $middle)][2];
                $median = $count % 2 === 1 ? $upper : $lower->plus($upper)->dividedBy(2, 6, RoundingMode::HalfUp);
                if ($median->isLessThanOrEqualTo(0) || $net->isLessThan($median->multipliedBy('1.5'))) {
                    continue;
                }

                $posted = $charge->posted_at->toDateString();
                $rows[] = [
                    'order_number' => $charge->order_number, 'shipment_id' => $charge->shipment_id, 'carrier' => $label->carrier,
                    'service' => $charge->service, 'destination_country' => $label->destination_country, 'weight_band_start_g' => $bucket,
                    'currency' => $charge->currency, 'net_cost' => (string) $net, 'peer_median' => (string) $median,
                    'above_median' => (string) $net->minus($median), 'peer_count' => $count,
                    'path' => route('shipping-billing.index', ['entry_id' => $charge->id, 'start_date' => $posted, 'end_date' => $posted], absolute: false),
                ];
            }
        }

        return [
            'window' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'timezone' => $store->shopTimezone()],
            'examined' => min($charges->count(), 1000), 'cohort_samples' => array_sum(array_map(count(...), $cohorts)),
            'partial' => $data['truncated'] || $charges->count() > 1000 || count($rows) > 100, 'rows' => array_slice($rows, 0, 100),
        ];
    }
}
