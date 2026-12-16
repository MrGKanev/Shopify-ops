<?php

namespace App\Application\Operations;

use App\Models\OperationalIssue;
use App\Models\WarehouseReceipt;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class TrackWarehouseReceiptReview
{
    /** @param array<string,mixed> $row */
    public function record(OperationalIssue $issue, array $row, CarbonImmutable $checkedAt): void
    {
        DB::transaction(function () use ($issue, $row, $checkedAt): void {
            $locked = OperationalIssue::query()->whereKey($issue->id)->lockForUpdate()->firstOrFail();
            $latest = $locked->entries()->where('kind', 'warehouse_recheck')->latest('id')->first();
            $previous = $latest->metadata ?? $locked->payload ?? [];
            if (isset($previous['shopify_checked_at']) && CarbonImmutable::parse($previous['shopify_checked_at'])->gt($checkedAt)) {
                return;
            }

            $snapshot = [
                'restocked_quantity' => $row['restocked_quantity'],
                'disposition_ids' => $row['disposition_ids'],
                'shopify_checked_at' => $checkedAt->toIso8601String(),
            ];
            if (array_replace($snapshot, array_intersect_key($previous, $snapshot)) !== $snapshot || ! isset($previous['shopify_checked_at'])) {
                $locked->recordEntry('warehouse_recheck', ['metadata' => $snapshot]);
            }
        }, 3);
    }

    /** @return array<string,mixed> */
    public function shopifySnapshot(OperationalIssue $issue): array
    {
        return $issue->entries()->where('kind', 'warehouse_recheck')->latest('id')->first()->metadata ?? $issue->payload ?? [];
    }

    /** @return array<string,mixed> */
    public function latest(OperationalIssue $issue): array
    {
        $original = $issue->payload ?? [];
        $shopify = $this->shopifySnapshot($issue);
        $receipts = WarehouseReceipt::query()->where('store_id', $issue->store_id)->whereNull('reverses_id')->whereDoesntHave('reversal')
            ->where('return_gid', $original['return_gid'])->where('fulfillment_line_gid', $original['fulfillment_line_gid'])
            ->where('location_gid', $original['location_gid'])->get(['id', 'quantity']);
        $received = $receipts->isEmpty() ? null : $receipts->sum('quantity');
        $restocked = (int) $shopify['restocked_quantity'];

        return [
            'warehouse_quantity' => $received,
            'restocked_quantity' => $restocked,
            'receipt_ids' => $receipts->modelKeys(),
            'disposition_ids' => $shopify['disposition_ids'],
            'shopify_checked_at' => $shopify['shopify_checked_at'] ?? null,
            'status' => self::status($received, $restocked),
        ];
    }

    public static function status(?int $received, int $restocked): string
    {
        return match (true) {
            $received === null => 'unverified',
            $restocked > $received => 'restocked_above_receipts',
            $received > $restocked => 'received_above_restock',
            default => 'matched',
        };
    }
}
