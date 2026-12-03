<?php

namespace App\Application\Operations;

use App\Models\PackagingEntry;
use App\Models\PackagingMaterial;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of the packaging ledger. Stock changes solely through entries an operator confirmed; nothing is
 * estimated from shipments and nothing is sent to Shopify.
 */
class RecordPackagingEntry
{
    /**
     * `quantity` is the amount counted (opening, count), received, used, or the signed change (adjustment).
     * Resubmitting the same submission key returns the entry already stored.
     *
     * @param  array{type: string, location: string, quantity: int, occurred_on: string, note?: string|null, submission_key?: string|null}  $input
     */
    public function handle(PackagingMaterial $material, array $input, User $user): PackagingEntry
    {
        return DB::transaction(function () use ($material, $input, $user): PackagingEntry {
            $material = $this->lock($material);
            $key = $input['submission_key'] ?? null;
            if ($key !== null && ($existing = PackagingEntry::query()->where('store_id', $material->store_id)->where('submission_key', $key)->first()) !== null) {
                return $existing;
            }
            if (! $material->active) {
                throw $this->invalid('type', __('This material is inactive. Reactivate it before recording stock.'));
            }

            $type = $input['type'];
            $quantity = $input['quantity'];
            $location = $this->location($material, $input['location']);
            $date = Carbon::parse($input['occurred_on'])->startOfDay();
            $effective = $material->entries()->effective()->where('location', $location);
            $opened = (clone $effective)->where('type', PackagingEntry::OPENING)->exists();

            if ($type === PackagingEntry::OPENING && $opened) {
                throw $this->invalid('type', __('This location already has an opening count. Record a physical count instead.'));
            }
            if ($type !== PackagingEntry::OPENING && ! $opened) {
                throw $this->invalid('type', __('Record an opening count for this location first.'));
            }
            // Dates may not cross a count, so date ranges reconcile the same way the ledger does.
            $boundary = (clone $effective)
                ->when($type !== PackagingEntry::COUNT, fn ($query) => $query->whereIn('type', [PackagingEntry::OPENING, PackagingEntry::COUNT]))
                ->orderByDesc('occurred_on')->first();
            if ($boundary !== null && $date->lt($boundary->occurred_on)) {
                throw $this->invalid('occurred_on', __('The date cannot be earlier than :date, already covered at this location.', ['date' => $boundary->occurred_on->toDateString()]));
            }

            $balance = $this->balance($material, $location);
            $change = match ($type) {
                PackagingEntry::USAGE => -$quantity,
                PackagingEntry::COUNT => $quantity - $balance,
                default => $quantity,
            };
            if ($balance + $change < 0) {
                throw $this->invalid('quantity', __('Recorded stock is only :balance. Record a physical count if the shelf shows otherwise.', ['balance' => $balance]));
            }

            return $material->entries()->create([
                'store_id' => $material->store_id,
                'location' => $location,
                'type' => $type,
                'quantity' => $change,
                'counted_quantity' => in_array($type, [PackagingEntry::OPENING, PackagingEntry::COUNT], true) ? $quantity : null,
                'occurred_on' => $date,
                'note' => $input['note'] ?? null,
                'submission_key' => $key,
                'user_id' => $user->getKey(),
            ]);
        });
    }

    /** Cancels an entry with an opposite one dated like the original, so period totals net out. */
    public function reverse(PackagingMaterial $material, PackagingEntry $entry, string $reason, User $user): PackagingEntry
    {
        return DB::transaction(function () use ($material, $entry, $reason, $user): PackagingEntry {
            $material = $this->lock($material);
            $entry = $material->entries()->whereKey($entry->getKey())->firstOrFail();
            if ($entry->type === PackagingEntry::REVERSAL || $entry->reversal()->exists()) {
                throw $this->invalid('reversal', __('This entry cannot be reversed again.'));
            }
            $later = $material->entries()->effective()->where('location', $entry->location)->where('id', '>', $entry->getKey());
            if ((clone $later)->where('type', PackagingEntry::COUNT)->exists()) {
                throw $this->invalid('reversal', __('A later physical count already covers this entry. Reverse that count first.'));
            }
            if ($entry->type === PackagingEntry::OPENING && $later->exists()) {
                throw $this->invalid('reversal', __('Reverse the later entries before the opening count.'));
            }
            if ($this->balance($material, $entry->location) - $entry->quantity < 0) {
                throw $this->invalid('reversal', __('Reversing this entry would make the stock negative.'));
            }

            return $material->entries()->create([
                'store_id' => $material->store_id,
                'location' => $entry->location,
                'type' => PackagingEntry::REVERSAL,
                'quantity' => -$entry->quantity,
                'occurred_on' => $entry->occurred_on,
                'note' => $reason,
                'reverses_entry_id' => $entry->getKey(),
                'user_id' => $user->getKey(),
            ]);
        });
    }

    private function lock(PackagingMaterial $material): PackagingMaterial
    {
        return PackagingMaterial::query()->whereKey($material->getKey())->lockForUpdate()->firstOrFail();
    }

    private function balance(PackagingMaterial $material, string $location): int
    {
        return (int) $material->entries()->where('location', $location)->sum('quantity');
    }

    /** Reuses the existing spelling of a location so capitalisation does not split its balance. */
    private function location(PackagingMaterial $material, string $location): string
    {
        $location = trim((string) preg_replace('/\s+/u', ' ', $location));
        $known = PackagingEntry::query()->where('store_id', $material->store_id)->distinct()->pluck('location');

        return (string) ($known->first(fn (string $name): bool => mb_strtolower($name) === mb_strtolower($location)) ?? $location);
    }

    private function invalid(string $field, string $message): ValidationException
    {
        return ValidationException::withMessages([$field => $message]);
    }
}
