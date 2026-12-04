<?php

namespace App\Application\Reports;

use App\Domain\Reports\ReplenishmentCalculator;
use App\Models\InboundStock;
use App\Models\ReplenishmentItem;
use App\Models\Store;
use Carbon\CarbonImmutable;

class SuggestReplenishment
{
    public function __construct(private readonly ReplenishmentCalculator $calculator) {}

    /**
     * Adds flat reorder_* values to forecast rows, so saved results and exports keep the inputs used.
     * Rows are unchanged while the store has no replenishment settings.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function handle(Store $store, array $rows, bool $salesIncomplete): array
    {
        if (! $store->exists) {
            return $rows;
        }
        $items = $store->replenishmentItems()->with('supplier')->get()->keyBy('sku_key');
        if ($items->isEmpty()) {
            return $rows;
        }
        $inbound = $store->inboundStocks()->whereNull('received_at')->get()->groupBy(fn (InboundStock $delivery): string => ReplenishmentItem::skuKey($delivery->sku));
        $variantsPerSku = array_count_values(array_map(fn (array $row): string => ReplenishmentItem::skuKey((string) $row['sku']), $rows));
        $today = CarbonImmutable::now($store->shopTimezone())->toDateString();

        return array_map(function (array $row) use ($items, $inbound, $variantsPerSku, $salesIncomplete, $today): array {
            $key = ReplenishmentItem::skuKey((string) $row['sku']);
            $item = $items->get($key);
            $status = match (true) {
                $item === null => 'not_configured',
                $variantsPerSku[$key] > 1 => 'duplicate_sku',
                $salesIncomplete => 'incomplete_sales',
                default => 'ok',
            };
            if ($status !== 'ok') {
                return $row + ['reorder_status' => $status, 'reorder_quantity' => null];
            }

            $settings = [
                'lead_time_days' => $item->lead_time_days ?? $item->supplier->lead_time_days,
                'safety_days' => $item->safety_days ?? $item->supplier->safety_days,
                'cover_days' => $item->cover_days ?? $item->supplier->cover_days,
                'minimum_quantity' => $item->minimum_quantity,
                'case_pack' => $item->case_pack,
            ];
            $deliveries = array_values($inbound->get($key)?->map(fn (InboundStock $delivery): array => ['quantity' => $delivery->quantity, 'expected_on' => $delivery->expected_on->toDateString()])->all() ?? []);
            $result = $this->calculator->calculate((int) $row['sold_30d'], (int) $row['stock'], $settings, $deliveries, $today);

            return $row + [
                'reorder_status' => $status,
                'reorder_quantity' => $result['quantity'],
                'reorder_supplier' => $item->supplier->name,
                'reorder_needed' => $result['needed'],
                'reorder_inbound' => $result['inbound_counted'],
                'reorder_inbound_later' => $result['inbound_later'],
                'reorder_inbound_overdue' => $result['inbound_overdue'],
                'reorder_lead_time_days' => $settings['lead_time_days'],
                'reorder_safety_days' => $settings['safety_days'],
                'reorder_cover_days' => $settings['cover_days'],
                'reorder_minimum_quantity' => $settings['minimum_quantity'],
                'reorder_case_pack' => $settings['case_pack'],
            ];
        }, $rows);
    }
}
