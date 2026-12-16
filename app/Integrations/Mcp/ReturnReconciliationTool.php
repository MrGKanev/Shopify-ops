<?php

namespace App\Integrations\Mcp;

use App\Application\Operations\TrackWarehouseReceiptReview;
use App\Models\OperationalIssue;
use App\Models\OrderObservation;
use App\Models\Store;
use App\Models\WarehouseReceipt;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ReturnReconciliationTool extends Tool
{
    protected string $description = 'Compare unreversed warehouse receipts with the latest saved Shopify restock checks for matching return lines and locations. Includes whether a subsequent saved order snapshot explicitly shows no refunds, shows a refund on the order, or leaves refund coverage unknown.';

    public function __construct(private readonly TrackWarehouseReceiptReview $reviews) {}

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
        $receipts = WarehouseReceipt::query()->where('store_id', $store->id)
            ->whereNull('reverses_id')->whereDoesntHave('reversal')->toBase()
            ->select(['return_gid', 'fulfillment_line_gid', 'location_gid'])
            ->selectRaw('SUM(quantity) AS received, MAX(created_at) AS latest_receipt_at, MAX(id) AS latest_receipt_id')
            ->groupBy('return_gid', 'fulfillment_line_gid', 'location_gid')
            ->orderByDesc('latest_receipt_id')->simplePaginate(25, page: $page);
        $cases = $store->operationalIssues()->where('source_tool', 'warehouse_receipt_comparison')
            ->whereIn('reference', array_column($receipts->items(), 'return_gid'))->latest('last_seen_at')->latest('id')
            ->get()->groupBy('reference');

        $rows = [];
        foreach ($receipts->items() as $receipt) {
            $case = $cases->get($receipt->return_gid)?->first(fn (OperationalIssue $case): bool => ($case->payload['fulfillment_line_gid'] ?? null) === $receipt->fulfillment_line_gid
                && ($case->payload['location_gid'] ?? null) === $receipt->location_gid);
            $check = $case === null ? [] : $this->reviews->shopifySnapshot($case);
            $checkedAt = $check['shopify_checked_at'] ?? null;
            $recent = is_string($checkedAt) && Carbon::parse($checkedAt)->gte(Carbon::parse($receipt->latest_receipt_at));
            $restocked = $check['restocked_quantity'] ?? null;
            $received = (int) $receipt->received;
            $orderNumber = $case?->payload['order_number'] ?? null;
            $rows[] = [
                'return_gid' => $receipt->return_gid,
                'fulfillment_line_gid' => $receipt->fulfillment_line_gid,
                'location_gid' => $receipt->location_gid,
                'order_number' => $orderNumber,
                'received_quantity' => $received,
                'restocked_quantity' => $restocked,
                'latest_receipt_at' => $receipt->latest_receipt_at,
                'shopify_checked_at' => $checkedAt,
                'restock_status' => $recent && is_int($restocked) ? TrackWarehouseReceiptReview::status($received, $restocked) : 'needs_shopify_check',
                'refund_status' => $this->refundStatus($store, $orderNumber, $receipt->latest_receipt_at),
                'receipt_path' => route('warehouse-receipts.index', ['return_gid' => $receipt->return_gid], absolute: false),
                'case_path' => $case === null ? null : route('operational-issues.show', $case, absolute: false),
            ];
        }

        return [
            'source_coverage' => 'local_receipts_and_saved_shopify_checks',
            'rows' => $rows,
            'page' => $page,
            'has_more' => $receipts->hasMorePages(),
        ];
    }

    private function refundStatus(Store $store, mixed $orderNumber, string $receiptAt): string
    {
        if (! is_string($orderNumber) || $orderNumber === '') {
            return 'refund_unknown';
        }

        $orders = OrderObservation::query()->where('store_id', $store->id)->latestPerShopifyOrder()
            ->where('order_number', ltrim($orderNumber, '#'))->limit(2)->get();
        $order = $orders->count() === 1 ? $orders->first() : null;
        $refunds = $order?->summary['refunds'] ?? null;
        if ($order === null || $order->observed_at->lt(Carbon::parse($receiptAt)) || ! is_array($refunds)) {
            return 'refund_unknown';
        }

        return $refunds === [] ? 'no_refund_on_order_snapshot' : 'order_refund_observed';
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['page' => $schema->integer()->min(1)->max(10000)];
    }
}
