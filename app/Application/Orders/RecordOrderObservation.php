<?php

namespace App\Application\Orders;

use App\Models\OrderObservation;
use App\Models\Store;
use App\Models\WebhookEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

class RecordOrderObservation
{
    public function webhook(WebhookEvent $event): ?OrderObservation
    {
        if (! str_starts_with($event->topic, 'orders/') || $event->payload_pruned_at !== null) {
            return null;
        }

        return $this->handle($event->store_id, $event->payload ?? [], $event->topic, $event->occurred_at, (string) $event->id);
    }

    /**
     * Records every order a Shopify batch lookup returned. Best effort: a failure is logged and never breaks the lookup.
     *
     * @param  array<int|string, list<array<string, mixed>>>  $ordersByNumber
     */
    public function batchLookup(Store $store, array $ordersByNumber): void
    {
        if (! $store->exists) {
            return;
        }

        $observedAt = now();
        try {
            foreach ($ordersByNumber as $orders) {
                foreach ($orders as $order) {
                    $this->handle($store->id, $order, 'shopify_batch_lookup', $observedAt);
                }
            }
        } catch (Throwable $exception) {
            Log::warning('Shopify batch observations could not be saved.', ['store_id' => $store->id, 'exception_type' => $exception::class]);
        }
    }

    /** @param array<string, mixed> $order */
    public function handle(int $storeId, array $order, string $source, CarbonInterface $observedAt, ?string $eventId = null): ?OrderObservation
    {
        $id = $order['id'] ?? null;
        $name = $order['name'] ?? $order['order_number'] ?? null;
        if ((! is_int($id) && ! is_string($id)) || ! ctype_digit((string) $id) || strlen((string) $id) > 32
            || (! is_string($name) && ! is_int($name))) {
            return null;
        }
        $number = ltrim(trim((string) $name), '#');
        if ($number === '' || mb_strlen($number) > 100) {
            return null;
        }

        $summary = $this->fields($order, ['name', 'order_number', 'financial_status', 'fulfillment_status', 'cancelled_at', 'closed_at',
            'created_at', 'updated_at', 'processed_at', 'currency', 'total_price', 'subtotal_price', 'total_tax', 'total_discounts', 'cancel_reason', 'test']);
        foreach ([
            'line_items' => ['id', 'variant_id', 'product_id', 'sku', 'quantity', 'current_quantity', 'fulfillable_quantity', 'fulfillment_status', 'requires_shipping', 'price', 'total_discount'],
            'refunds' => ['id', 'created_at', 'processed_at', 'total_refunded', 'currency'],
            'transactions' => ['id', 'kind', 'status', 'amount', 'currency', 'processed_at'],
            'fulfillments' => ['id', 'status', 'shipment_status', 'tracking_company', 'created_at', 'updated_at'],
        ] as $key => $fields) {
            if (is_array($order[$key] ?? null)) {
                $summary[$key] = array_values(array_map(fn (array $row): array => $this->fields($row, $fields), array_filter($order[$key], is_array(...))));
            }
        }

        $identity = ['store_id' => $storeId, 'source' => mb_substr($source, 0, 40), 'source_key' => $eventId ?? hash('sha256', json_encode([$id, $number, $summary], JSON_THROW_ON_ERROR))];

        $observation = OrderObservation::query()->firstOrCreate($identity, [
            'order_number' => $number, 'shopify_id' => (string) $id, 'first_observed_at' => $observedAt, 'observed_at' => $observedAt, 'summary' => $summary,
        ]);
        if ($eventId === null && ! $observation->wasRecentlyCreated) {
            OrderObservation::query()->whereKey($observation->id)->where('observed_at', '<', $observedAt)->update(['observed_at' => $observedAt]);
        }

        return $observation;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys
     * @return array<string, bool|int|float|string|null>
     */
    private function fields(array $data, array $keys): array
    {
        $fields = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $data) && (is_scalar($data[$key]) || $data[$key] === null)) {
                $fields[$key] = $data[$key];
            }
        }

        return $fields;
    }
}
