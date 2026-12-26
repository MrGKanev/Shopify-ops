<?php

namespace App\Application\Orders;

use App\Integrations\Shopify\Contracts\ShopifyOrders;
use App\Models\Store;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Carrier deliveries Shopify reports for a shipment's order and tracking number.
 * Shopify only knows milestones for carriers it tracks, so a missing entry is not evidence of non-delivery.
 */
class LoadShopifyDeliveries
{
    public function __construct(private readonly ShopifyOrders $shopify) {}

    /**
     * @param  iterable<array{order_number: mixed, tracking_number: mixed}>  $shipments
     * @return array<string, string> Delivery timestamps keyed by self::key(); empty when Shopify is unavailable.
     */
    public function handle(Store $store, iterable $shipments): array
    {
        if ($store->missingShopifyCredentials()) {
            return [];
        }

        $orderNumbers = [];

        foreach ($shipments as $shipment) {
            $orderNumber = self::orderNumber($shipment['order_number']);

            if ($orderNumber !== null && self::key($orderNumber, $shipment['tracking_number']) !== null) {
                $orderNumbers[$orderNumber] = true;
            }
        }

        $deliveredAt = [];

        try {
            foreach (array_chunk(array_map('strval', array_keys($orderNumbers)), 50) as $chunk) {
                foreach ($this->shopify->deliveryEvidenceByOrderNumbers($store, $chunk) as $orderNumber => $orders) {
                    foreach ($orders as $order) {
                        foreach ($order['fulfillments'] ?? [] as $fulfillment) {
                            $delivered = $fulfillment['delivered_at'] ?? null;

                            if (! is_string($delivered) || ($timestamp = strtotime($delivered)) === false || $timestamp > now()->getTimestamp()) {
                                continue;
                            }

                            foreach ($fulfillment['tracking_numbers'] ?? [] as $trackingNumber) {
                                $key = self::key((string) $orderNumber, $trackingNumber);

                                if ($key !== null) {
                                    $deliveredAt[$key] = $delivered;
                                }
                            }
                        }
                    }
                }
            }
        } catch (Throwable $exception) {
            Log::warning('Shopify delivery evidence unavailable.', ['store_id' => $store->id, 'exception_type' => $exception::class]);

            return [];
        }

        return $deliveredAt;
    }

    /**
     * Order number without "#" and tracking number without case or whitespace differences; null when either cannot match.
     */
    public static function key(mixed $orderNumber, mixed $trackingNumber): ?string
    {
        $order = self::orderNumber($orderNumber);
        $tracking = is_scalar($trackingNumber) ? mb_strtoupper((string) preg_replace('/\s+/', '', (string) $trackingNumber)) : '';

        return $order === null || $tracking === '' ? null : $order.'|'.$tracking;
    }

    private static function orderNumber(mixed $orderNumber): ?string
    {
        $clean = is_string($orderNumber) ? ltrim(trim($orderNumber), '#') : '';

        return preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $clean) === 1 ? $clean : null;
    }
}
