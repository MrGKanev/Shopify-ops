<?php

namespace App\Application\Reports;

use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Support\Arr;

/**
 * Orders with several non-voided labels observed in the last 30 days, or shipments with several imported base label charges.
 */
class FindDuplicateShipmentCharges
{
    public function __construct(private readonly ShippingBillingCosts $billing) {}

    /** @return array<string,mixed> */
    public function handle(Store $store, int $page = 1): array
    {
        $since = now('UTC')->subDays(30);
        $today = today($store->shopTimezone());
        $billingStart = $today->copy()->subDays(29)->toDateString();
        $labels = $store->shipmentMovementObservations()->forStoreAccount($store)
            ->where('classification', '!=', 'voided')->whereBetween('checked_at', [$since, now('UTC')]);
        $labelOrders = (clone $labels)->select('order_number')->groupBy('order_number')
            ->havingRaw('COUNT(DISTINCT shipment_id) > 1')->toBase();
        $charged = $store->shippingBillingEntries()->forStoreAccount($store)->labelCharges()->postedThrough($today->toDateString());
        $chargedOrders = (clone $charged)->select('order_number')->groupBy('order_number', 'shipment_id')
            ->havingRaw('COUNT(*) > 1')->havingRaw('MAX(posted_at) >= ?', [$billingStart])->toBase();
        $orders = $store->getConnection()->query()->fromSub($labelOrders->union($chargedOrders), 'review_orders')
            ->orderBy('order_number')->simplePaginate(20, page: $page);
        $names = array_column($orders->items(), 'order_number');
        $labelsByOrder = $labels->whereIn('order_number', $names)->get(['order_number', 'shipment_id'])
            ->groupBy('order_number');
        $chargesByOrder = $charged->whereIn('order_number', $names)->get(['id', 'order_number', 'shipment_id', 'posted_at'])
            ->groupBy('order_number');
        $data = $this->billing->forShipments($store, array_values($chargesByOrder->flatten(1)->pluck('shipment_id')->unique()->all()));
        $groups = collect($data['groups'])->groupBy('order_number');
        $rows = [];
        foreach ($names as $name) {
            $entries = $chargesByOrder->get($name);
            $duplicates = $entries?->groupBy('shipment_id')->filter(fn ($rows): bool => $rows->count() > 1
                && $rows->contains(fn (ShippingBillingEntry $entry): bool => $entry->posted_at->toDateString() >= $billingStart))->keys()->all() ?? [];
            $billingGroups = $data['truncated'] ? [] : ($groups->get(ltrim($name, '#'))?->whereIn('shipment_id', $duplicates)
                ->map(fn (array $group): array => Arr::only($group, ['shipment_id', 'currency', 'charges', 'credits', 'refunds', 'base_count', 'identity_conflict']))->values()->all() ?? []);
            $rows[] = [
                'order_number' => $name,
                'active_label_count' => $labelsByOrder->get($name)?->pluck('shipment_id')->unique()->count() ?? 0,
                'duplicate_charged_shipments' => count($duplicates),
                'billing_groups' => $billingGroups,
            ];
        }

        return [
            'source_coverage' => 'local_shipstation_checks_and_imported_charges',
            'billing_partial' => $data['truncated'], 'rows' => $rows, 'page' => $page, 'has_more' => $orders->hasMorePages(),
        ];
    }
}
