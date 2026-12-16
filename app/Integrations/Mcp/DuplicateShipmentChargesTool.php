<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\ShippingBillingCosts;
use App\Models\ShipmentMovementObservation;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class DuplicateShipmentChargesTool extends Tool
{
    protected string $description = 'Find orders with multiple locally observed non-voided labels and shipments with multiple imported base label charges in the last 30 days. Shows refunds net of reversals. These are review candidates.';

    public function __construct(private readonly ShippingBillingCosts $billing) {}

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
        $since = now('UTC')->subDays(30);
        $today = today($store->shopTimezone());
        $billingStart = $today->copy()->subDays(29)->toDateString();
        $labels = $store->shipmentMovementObservations()
            ->where('account_fingerprint', ShipmentMovementObservation::accountFingerprint($store))
            ->where('classification', '!=', 'voided')->whereBetween('checked_at', [$since, now('UTC')]);
        $labelOrders = (clone $labels)->select('order_number')->groupBy('order_number')
            ->havingRaw('COUNT(DISTINCT shipment_id) > 1')->toBase();
        $charged = $store->shippingBillingEntries()->where('account_fingerprint', ShippingBillingEntry::accountFingerprint($store))
            ->where('excluded', false)->where('type', 'label_charge')->where('posted_at', '<', $today->copy()->addDay()->toDateString());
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

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['page' => $schema->integer()->min(1)->max(10000)];
    }
}
