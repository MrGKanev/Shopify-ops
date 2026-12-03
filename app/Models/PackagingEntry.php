<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Database\Factories\PackagingEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One manually confirmed, append-only stock movement. `quantity` is the signed change; a count stores the difference
 * between the counted and the recorded stock. Mistakes are corrected by a reversal, never by editing.
 *
 * @property int $packaging_material_id
 * @property string $location
 * @property string $type
 * @property int $quantity
 * @property int|null $counted_quantity
 * @property Carbon $occurred_on
 * @property string|null $note
 * @property int|null $reverses_entry_id
 * @property-read PackagingMaterial $material
 */
#[Fillable(['store_id', 'packaging_material_id', 'location', 'type', 'quantity', 'counted_quantity', 'occurred_on', 'note', 'reverses_entry_id', 'submission_key', 'user_id'])]
class PackagingEntry extends Model
{
    /** @use HasFactory<PackagingEntryFactory> */
    use BelongsToStore, HasFactory;

    public const OPENING = 'opening';

    public const RECEIPT = 'receipt';

    public const USAGE = 'usage';

    public const ADJUSTMENT = 'adjustment';

    public const COUNT = 'count';

    public const REVERSAL = 'reversal';

    /** Types an operator can record; reversals are created from an existing entry. */
    public const RECORDABLE = [self::OPENING, self::RECEIPT, self::USAGE, self::ADJUSTMENT, self::COUNT];

    public const LABELS = [
        self::OPENING => 'Opening count',
        self::RECEIPT => 'Receipt',
        self::USAGE => 'Confirmed usage',
        self::ADJUSTMENT => 'Adjustment',
        self::COUNT => 'Physical count',
        self::REVERSAL => 'Reversal',
    ];

    /**
     * Entries that are neither reversals nor reversed.
     *
     * @param  Builder<PackagingEntry>  $query
     */
    public function scopeEffective(Builder $query): void
    {
        $query->whereNull('reverses_entry_id')->whereDoesntHave('reversal');
    }

    /** @return BelongsTo<PackagingMaterial, $this> */
    public function material(): BelongsTo
    {
        return $this->belongsTo(PackagingMaterial::class, 'packaging_material_id');
    }

    /** @return BelongsTo<PackagingEntry, $this> */
    public function reversedEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_entry_id');
    }

    /** @return HasOne<PackagingEntry, $this> */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_entry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'counted_quantity' => 'integer', 'occurred_on' => 'date'];
    }
}
