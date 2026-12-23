<?php

namespace App\Application\Reports;

use App\Models\ShipmentMovementObservation;
use App\Models\Store;
use Brick\Math\BigDecimal;

/**
 * Locally confirmed void labels whose single imported charge has no, or not enough, label credit after its refund due date.
 */
class FindVoidedLabelsWithoutCredit
{
    public const int DEFAULT_REVIEW_DAYS = 14;

    public function __construct(private readonly ShippingBillingCosts $billing) {}

    /** @return array<string,mixed> */
    public function handle(Store $store, int $page = 1): array
    {
        $today = today($store->shopTimezone());
        $voided = $store->shipmentMovementObservations()->forStoreAccount($store)
            ->where('classification', 'voided')->where('checked_at', '<', $today->copy()->addDay()->utc())
            ->latest('checked_at')->latest('id')->simplePaginate(20, page: $page);
        $ids = array_values($voided->getCollection()->map(fn (ShipmentMovementObservation $label): string => $label->shipment_id)->all());
        $base = $store->shippingBillingEntries()->forStoreAccount($store)->labelCharges()
            ->whereIn('shipment_id', $ids)->postedThrough($today->toDateString())->get()->groupBy('shipment_id');
        $data = $this->billing->forShipments($store, $ids);
        $rows = [];
        $unverified = 0;
        foreach ($voided->items() as $label) {
            $charges = $base->get($label->shipment_id);
            $charge = $charges?->count() === 1 ? $charges->first() : null;
            $match = $charge === null || $data['truncated'] ? null : $this->billing->match(
                $data['groups'], $label->shipment_id, $charge->order_id, $label->order_number, $charge->currency,
            );
            if ($match === null || $match['base_count'] !== 1 || $match['refund_status'] === 'review_required') {
                $unverified++;

                continue;
            }

            $voidDate = $label->checked_at->setTimezone($store->shopTimezone());
            $fallback = $match['expected_refund'] === null && $voidDate->addDays(self::DEFAULT_REVIEW_DAYS)->toDateString() <= $today->toDateString()
                && BigDecimal::of($match['refunds'])->isZero() && BigDecimal::of($charge->amount)->isGreaterThan(0);
            if ($match['refund_status'] !== 'overdue' && ! $fallback) {
                continue;
            }

            $posted = $charge->posted_at->toDateString();
            $rows[] = [
                'order_number' => $label->order_number, 'shipment_id' => $label->shipment_id,
                'void_observed_at' => $label->checked_at,
                'charge' => $charge->amount, 'currency' => $charge->currency, 'net_label_refund' => $match['refunds'],
                'outstanding_refund' => $match['outstanding_refund'],
                'due_date' => $match['refund_due_at'] ?? $voidDate->addDays(self::DEFAULT_REVIEW_DAYS)->toDateString(),
                'basis' => $fallback ? 'no_credit_after_review_window' : 'configured_refund_overdue',
                'path' => route('shipping-billing.index', ['entry_id' => $charge->id, 'start_date' => $posted, 'end_date' => $posted], absolute: false),
            ];
        }

        return [
            'source_coverage' => 'local_void_confirmations_and_imported_billing',
            'examined' => $voided->count(), 'unverified' => $unverified,
            'rows' => $rows, 'page' => $page, 'has_more' => $voided->hasMorePages(),
        ];
    }
}
