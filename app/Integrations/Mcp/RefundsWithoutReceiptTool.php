<?php

namespace App\Integrations\Mcp;

use App\Models\OrderObservation;
use App\Models\Store;
use App\Models\WarehouseReceipt;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class RefundsWithoutReceiptTool extends Tool
{
    protected string $description = 'Find refunded orders with one locally confirmed expected Shopify return and no unreversed warehouse receipt. Separately lists refunds that cannot be linked confidently to one return. Uses local order snapshots and recent saved Return RMA reports.';

    public function handle(Request $request): Response
    {
        $input = $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:10000']]);
        $store = request()->attributes->get('activeStore');
        abort_unless($store instanceof Store, 401);

        return Response::json($this->report($store, (int) ($input['page'] ?? 1)));
    }

    /** @return array<string,mixed> */
    public function report(Store $store, int $page = 1): array
    {
        $orders = OrderObservation::query()->where('store_id', $store->id)->latestPerShopifyOrder()
            ->where('observed_at', '>=', now('UTC')->subDays(30))
            ->latest('observed_at')->latest('id')->simplePaginate(25, page: $page);
        $refunds = $orders->getCollection()->filter(fn (OrderObservation $order): bool => in_array($order->summary['financial_status'] ?? null, ['refunded', 'partially_refunded'], true)
            || collect((array) ($order->summary['refunds'] ?? []))->contains(fn (array $refund): bool => (float) ($refund['total_refunded'] ?? 0) > 0));
        $ids = $refunds->pluck('shopify_id')->flip();
        $references = [];
        $runs = $store->reportRuns()->where('tool', 'return_rma')->where('status', 'completed')
            ->whereNotNull('result')->latest('finished_at')->latest('id')->limit(10)->get();
        foreach ($runs as $run) {
            foreach ($run->result()?->meta['returnReferences'] ?? [] as $reference) {
                if ($ids->has($reference['shopify_id'])) {
                    $references[$reference['shopify_id']][$reference['return_gid']] ??= $reference;
                }
            }
        }

        $expected = collect($references)->map(fn (array $returns): array => array_values(array_filter($returns,
            fn (array $return): bool => $return['has_return_lines'] && in_array($return['status'], ['OPEN', 'CLOSED'], true))));
        $received = WarehouseReceipt::query()->where('store_id', $store->id)->whereNull('reverses_id')->whereDoesntHave('reversal')
            ->whereIn('return_gid', $expected->flatten(1)->pluck('return_gid'))->distinct()->pluck('return_gid')->flip();
        $rows = [];
        foreach ($refunds as $order) {
            $matches = $expected->get($order->shopify_id, []);
            $return = count($matches) === 1 ? $matches[0] : null;
            if ($return !== null && $received->has($return['return_gid'])) {
                continue;
            }

            $rows[] = [
                'order_number' => $order->order_number, 'shopify_id' => $order->shopify_id,
                'refund_status' => $order->summary['financial_status'] ?? null, 'observed_at' => $order->observed_at,
                'return_gid' => $return['return_gid'] ?? null,
                'status' => $return === null ? 'return_link_unverified' : 'no_local_warehouse_receipt',
                'receipt_path' => $return === null ? null : route('warehouse-receipts.index', ['return_gid' => $return['return_gid']], absolute: false),
            ];
        }

        return ['source_coverage' => 'local_order_refunds_and_saved_return_reports', 'examined' => $orders->count(),
            'rows' => $rows, 'page' => $page, 'has_more' => $orders->hasMorePages()];
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['page' => $schema->integer()->min(1)->max(10000)];
    }
}
