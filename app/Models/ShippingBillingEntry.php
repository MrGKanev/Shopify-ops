<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShipStationAccount;
use App\Models\Concerns\BelongsToStore;
use Carbon\CarbonImmutable;
use Database\Factories\ShippingBillingEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['store_id', 'account_fingerprint', 'source_account', 'transaction_id', 'shipment_id', 'order_id', 'order_number', 'tracking_number', 'type', 'amount', 'currency', 'posted_at', 'carrier', 'service', 'package', 'skus', 'reason', 'statement_reference', 'file_hash', 'payload_hash', 'weight_evidence', 'dispute_status', 'review_note', 'excluded', 'expected_refund', 'refund_due_at'])]
class ShippingBillingEntry extends Model
{
    /** @use HasFactory<ShippingBillingEntryFactory> */
    use BelongsToShipStationAccount, BelongsToStore, HasFactory;

    /**
     * Base label charges that are not excluded from billing totals.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function labelCharges(Builder $query): void
    {
        $query->where('excluded', false)->where('type', 'label_charge');
    }

    /**
     * Entries posted on or after the start date and on or before the end date (both Y-m-d, inclusive).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function postedBetween(Builder $query, string $startDate, string $endDate): void
    {
        $query->where('posted_at', '>=', $startDate)->postedThrough($endDate);
    }

    /**
     * Entries posted on or before the inclusive Y-m-d end date.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function postedThrough(Builder $query, string $endDate): void
    {
        $query->where('posted_at', '<', CarbonImmutable::parse($endDate)->addDay()->toDateString());
    }

    protected function casts(): array
    {
        return ['amount' => 'decimal:6', 'expected_refund' => 'decimal:6', 'posted_at' => 'immutable_date', 'refund_due_at' => 'immutable_date', 'excluded' => 'boolean', 'review_note' => 'encrypted', 'weight_evidence' => 'array'];
    }
}
