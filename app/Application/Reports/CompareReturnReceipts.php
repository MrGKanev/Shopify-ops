<?php

namespace App\Application\Reports;

use App\Application\Operations\RaiseOperationalIssue;
use App\Models\Store;
use App\Models\WarehouseReceipt;
use Carbon\CarbonImmutable;

class CompareReturnReceipts
{
    public function __construct(private readonly RaiseOperationalIssue $issues) {}

    /** @param list<array<string,mixed>> $returns
     * @return list<array<string,mixed>>
     */
    public function handle(Store $store, array $returns, CarbonImmutable $checkedAt): array
    {
        $local = [];
        $databaseTime = $checkedAt->setTimezone((string) config('app.timezone'));
        foreach (array_chunk(array_column($returns, 'id'), 200) as $returnIds) {
            $receipts = WarehouseReceipt::query()->where('store_id', $store->id)->whereIn('return_gid', $returnIds)
                ->whereNull('reverses_id')->where('created_at', '<=', $databaseTime)
                ->whereDoesntHave('reversal', fn ($query) => $query->where('created_at', '<=', $databaseTime))
                ->get(['id', 'return_gid', 'fulfillment_line_gid', 'location_gid', 'quantity']);
            foreach ($receipts as $receipt) {
                $group = $local[$receipt->return_gid][$receipt->fulfillment_line_gid][$receipt->location_gid] ?? ['quantity' => 0, 'ids' => []];
                $group['quantity'] += $receipt->quantity;
                $group['ids'][] = $receipt->id;
                $local[$receipt->return_gid][$receipt->fulfillment_line_gid][$receipt->location_gid] = $group;
            }
        }

        $rows = [];
        foreach ($returns as $return) {
            $shopify = [];
            $seen = [];
            foreach ($return['reverse_lines'] as $line) {
                $lineId = $line['fulfillmentLineItem']['id'] ?? null;
                if (! is_string($lineId)) {
                    continue;
                }
                foreach ($line['dispositions'] as $disposition) {
                    $id = $disposition['id'] ?? null;
                    $location = $disposition['location']['id'] ?? null;
                    if (($disposition['type'] ?? null) !== 'RESTOCKED' || ! is_string($id) || isset($seen[$id])
                        || ! is_string($location) || $location === '' || (int) $disposition['quantity'] < 1
                        || CarbonImmutable::parse($disposition['createdAt'])->gt($checkedAt)) {
                        continue;
                    }
                    $seen[$id] = true;
                    $group = $shopify[$lineId][$location] ?? ['quantity' => 0, 'ids' => []];
                    $group['quantity'] += (int) $disposition['quantity'];
                    $group['ids'][] = $id;
                    $shopify[$lineId][$location] = $group;
                }
            }

            $comparedLines = [];
            foreach ($return['return_lines'] as $line) {
                $lineId = $line['fulfillmentLineItem']['id'] ?? null;
                if (! is_string($lineId) || isset($comparedLines[$lineId])) {
                    continue;
                }
                $comparedLines[$lineId] = true;
                $receipts = $local[$return['id']][$lineId] ?? [];
                $restocks = $shopify[$lineId] ?? [];
                $locations = array_keys($receipts + $restocks);
                foreach ($locations === [] ? [''] : $locations as $location) {
                    $received = $receipts[$location]['quantity'] ?? null;
                    $restocked = $restocks[$location]['quantity'] ?? 0;
                    $row = [
                        'return_gid' => $return['id'], 'return_name' => $return['name'], 'order_number' => $return['order']['name'],
                        'fulfillment_line_gid' => $lineId, 'location_gid' => $location,
                        'sku' => $line['fulfillmentLineItem']['lineItem']['sku'] ?? '',
                        'warehouse_quantity' => $received, 'restocked_quantity' => $restocked,
                        'receipt_ids' => $receipts[$location]['ids'] ?? [], 'disposition_ids' => $restocks[$location]['ids'] ?? [],
                        'status' => match (true) {
                            $received === null => 'unverified',
                            $restocked > $received => 'restocked_above_receipts',
                            $received > $restocked => 'received_above_restock',
                            default => 'matched',
                        },
                    ];
                    $rows[] = [...$row, 'case_id' => $this->reviewCase($store, $row)];
                }
            }
        }

        return $rows;
    }

    /** @param array<string,mixed> $row */
    private function reviewCase(Store $store, array $row): ?int
    {
        if (! in_array($row['status'], ['restocked_above_receipts', 'received_above_restock'], true)) {
            return null;
        }
        $evidence = [$row['return_gid'], $row['fulfillment_line_gid'], $row['location_gid'],
            $row['warehouse_quantity'], $row['restocked_quantity']];
        $fingerprint = RaiseOperationalIssue::fingerprint('warehouse_receipt_comparison', json_encode($evidence, JSON_THROW_ON_ERROR));
        $existing = $store->operationalIssues()->where('fingerprint', $fingerprint)->first();
        if ($existing !== null) {
            return $existing->id;
        }

        return $this->issues->handle($store, [
            'source_tool' => 'warehouse_receipt_comparison', 'fingerprint' => $fingerprint,
            'reference' => $row['return_gid'], 'title' => 'Warehouse receipt and Shopify restock quantities differ',
            'priority' => 'normal', 'payload' => $row,
        ], reopenIgnored: false)->id;
    }
}
