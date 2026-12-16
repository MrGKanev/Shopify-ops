<?php

namespace App\Integrations\Mcp;

use App\Models\OrderObservation;
use App\Models\ShipmentMovementObservation;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class OrdersNeedingAttentionTool extends Tool
{
    private const LOOKBACK_DAYS = 180;

    private const PARTIAL_STALL_DAYS = 45;

    protected string $description = 'Review the latest local Shopify order observations from the last 180 days for paid orders with no local shipment evidence after the store import grace period, partial fulfillment without progress for 45 days, and cancelled orders with a non-voided label check after cancellation. Continue paging even through empty findings.';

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
        $timezone = $store->shopTimezone();
        $now = now($timezone);
        $start = $now->copy()->subDays(self::LOOKBACK_DAYS);
        $grace = $store->importGraceHours();
        $orders = OrderObservation::query()->where('store_id', $store->id)->latestPerShopifyOrder()
            ->whereBetween('observed_at', [$start->copy()->utc(), $now->copy()->utc()])
            ->latest('observed_at')->latest('id')->simplePaginate(25, page: $page);
        $numbers = $orders->getCollection()->pluck('order_number')->unique();
        $names = $numbers->merge($numbers->map(fn (string $number): string => '#'.$number))->all();
        $shipments = $store->shipmentMovementObservations()
            ->where('account_fingerprint', ShipmentMovementObservation::accountFingerprint($store))
            ->whereIn('order_number', $names)->where('checked_at', '<=', $now->copy()->utc())
            ->get(['order_number', 'shipment_id', 'classification', 'checked_at', 'last_progress_at'])
            ->groupBy(fn (ShipmentMovementObservation $row): string => ltrim($row->order_number, '#'));
        $declarations = DB::table('shipment_weight_declarations')->where('store_id', $store->id)
            ->where('account_fingerprint', ShippingBillingEntry::accountFingerprint($store))
            ->whereIn('order_number', $numbers)->distinct()->pluck('order_number')->flip();
        $rows = [];
        foreach ($orders->items() as $order) {
            $summary = $order->summary ?? [];
            if (($summary['test'] ?? false) === true) {
                continue;
            }

            $status = $summary['fulfillment_status'] ?? null;
            $created = $this->date($summary['created_at'] ?? null);
            $cancelled = $this->date($summary['cancelled_at'] ?? null);
            $labels = $shipments->get($order->order_number);
            $knownFulfillments = collect((array) ($summary['fulfillments'] ?? []))
                ->filter(fn (array $fulfillment): bool => in_array($fulfillment['status'] ?? null, ['success', 'open', 'pending'], true));
            $finding = null;
            $since = null;
            $activeLabel = null;

            if ($cancelled !== null && $cancelled->lte($now)) {
                $activeLabel = $labels?->whereNotIn('classification', ['voided', 'delivered'])
                    ->filter(fn (ShipmentMovementObservation $label): bool => $label->checked_at->gte($cancelled))
                    ->sortByDesc('checked_at')->first();
                if ($activeLabel !== null) {
                    $finding = 'cancelled_with_active_label';
                    $since = $cancelled;
                }
            } elseif ($created !== null && $created->betweenIncluded($start, $now)) {
                if ($status === 'partial') {
                    $fulfillmentDates = $knownFulfillments->map(fn (array $fulfillment): ?Carbon => $this->date($fulfillment['created_at'] ?? null));
                    $since = $fulfillmentDates->merge($labels?->where('classification', '!=', 'voided')->pluck('last_progress_at') ?? [])->filter()->max();
                    if ($since !== null && $since->lte($now->copy()->subDays(self::PARTIAL_STALL_DAYS))) {
                        $finding = 'partial_without_progress';
                    }
                } elseif (($summary['financial_status'] ?? null) === 'paid' && array_key_exists('fulfillment_status', $summary)
                    && in_array($status, [null, 'unfulfilled'], true) && $knownFulfillments->isEmpty()
                    && $labels === null && ! $declarations->has($order->order_number)
                    && $created->lte($now->copy()->subHours($grace))
                    && collect((array) ($summary['line_items'] ?? []))->contains(fn (array $item): bool => ($item['requires_shipping'] ?? null) === true
                        && (int) ($item['fulfillable_quantity'] ?? 0) > 0)) {
                    $finding = 'paid_without_local_shipment';
                    $since = $created;
                }
            }

            if ($finding !== null) {
                $rows[] = [
                    'order_number' => $order->order_number,
                    'shopify_id' => $order->shopify_id,
                    'finding' => $finding,
                    'since' => $since,
                    'order_observed_at' => $order->observed_at,
                    'shipment_id' => $activeLabel?->shipment_id,
                    'shipment_checked_at' => $activeLabel?->checked_at,
                ];
            }
        }

        return [
            'source_coverage' => 'latest_local_order_and_shipment_observations',
            'window' => ['start_date' => $start->toDateString(), 'end_date' => $now->toDateString(), 'timezone' => $timezone],
            'paid_grace_hours' => $grace,
            'partial_stall_days' => self::PARTIAL_STALL_DAYS,
            'examined' => $orders->count(),
            'rows' => $rows,
            'page' => $page,
            'has_more' => $orders->hasMorePages(),
        ];
    }

    private function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}T/', $value) !== 1) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (InvalidFormatException) {
            return null;
        }
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['page' => $schema->integer()->min(1)->max(10000)];
    }
}
