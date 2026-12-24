<?php

namespace App\Application\Reports;

use App\Enums\IssueStatus;
use App\Models\ShipmentMovementObservation;
use App\Models\Store;

/**
 * Open, verified Shopify-to-ShipStation differences after a push, reported by changed field name without address values.
 */
class FindPostPushChanges
{
    /** @return array<string,mixed> */
    public function handle(Store $store, int $page = 1): array
    {
        $cases = $store->operationalIssues()->where('source_tool', 'order_changed_after_push')
            ->whereIn('status', IssueStatus::active())->latest('last_seen_at')->latest('id')->simplePaginate(25, page: $page);
        $numbers = $cases->getCollection()->map(fn ($case): string => ltrim((string) ($case->payload['order_number'] ?? ''), '#'))->unique();
        $labels = $store->shipmentMovementObservations()->forStoreAccount($store)
            ->whereIn('order_number', $numbers->merge($numbers->map(fn (string $number): string => '#'.$number)))
            ->where('classification', '!=', 'voided')->latest('checked_at')
            ->get(['order_number', 'shipment_id', 'checked_at'])->groupBy(fn (ShipmentMovementObservation $label): string => ltrim($label->order_number, '#'));
        $rows = [];
        foreach ($cases->items() as $case) {
            $order = ltrim((string) ($case->payload['order_number'] ?? ''), '#');
            $diff = (array) ($case->payload['diff'] ?? []);
            $label = $labels->get($order)?->first();
            $rows[] = [
                'order_number' => $order,
                'changed_fields' => $this->changedFields($diff),
                'shipstation_status' => $case->payload['shipstation_status'] ?? null,
                'pushed_at' => $case->payload['pushed_at'] ?? null,
                'last_seen_at' => $case->last_seen_at,
                'observed_shipment_id' => $label?->shipment_id,
                'last_label_check_at' => $label?->checked_at,
                'path' => route('operational-issues.show', $case, absolute: false),
            ];
        }

        return ['source_coverage' => 'verified_local_post_push_cases', 'rows' => $rows, 'page' => $page, 'has_more' => $cases->hasMorePages()];
    }

    /**
     * @param  array<array-key,mixed>  $diff
     * @return list<string>
     */
    private function changedFields(array $diff): array
    {
        $keys = array_keys($diff);
        $fields = array_values(array_intersect(['items', 'requestedShippingService'], $keys));
        if (array_filter($keys, fn ($key): bool => is_string($key) && str_starts_with($key, 'shipTo.')) !== []) {
            $fields[] = 'shipping_address';
        }
        if (isset($diff['items'])) {
            $expected = array_column($diff['items']['shopify'] ?? [], 'quantity', 'key');
            $actual = array_column($diff['items']['shipstation'] ?? [], 'quantity', 'key');
            if (array_intersect_key($expected, $actual) != array_intersect_key($actual, $expected)) {
                $fields[] = 'quantities';
            }
        }

        return $fields;
    }
}
