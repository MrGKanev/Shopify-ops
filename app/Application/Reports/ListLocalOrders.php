<?php

namespace App\Application\Reports;

use App\Models\OrderObservation;
use App\Models\Store;

/**
 * Latest locally saved observation per Shopify order, filtered by order number, Shopify ID or observation date.
 */
class ListLocalOrders
{
    /**
     * @param  array{order_number?:string|null,shopify_id?:string|null,observed_since?:string|null,page?:int|null}  $input
     * @return array<string,mixed>
     */
    public function handle(Store $store, array $input): array
    {
        $query = OrderObservation::query()->where('store_id', $store->id)->latestPerShopifyOrder();
        if (isset($input['shopify_id'])) {
            $query->where('shopify_id', $input['shopify_id']);
        }
        if (isset($input['order_number'])) {
            $query->where('order_number', ltrim(trim($input['order_number']), '#'));
        }
        if (isset($input['observed_since'])) {
            $query->where('observed_at', '>=', $input['observed_since'].' 00:00:00');
        }

        $orders = $query
            ->latest('observed_at')->latest('id')
            ->simplePaginate(25, ['id', 'order_number', 'shopify_id', 'source', 'observed_at', 'summary'], 'page', $input['page'] ?? 1);

        return [
            'orders' => $orders->getCollection()->map(fn (OrderObservation $order): array => [
                ...$order->only(['order_number', 'shopify_id', 'source', 'observed_at']),
                'financial_status' => $order->summary['financial_status'] ?? null,
                'fulfillment_status' => $order->summary['fulfillment_status'] ?? null,
                'order_updated_at' => $order->summary['updated_at'] ?? null,
            ])->all(),
            'page' => $orders->currentPage(),
            'has_more' => $orders->hasMorePages(),
        ];
    }
}
