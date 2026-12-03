<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Database\Factories\PackagingMaterialFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A consumable (box, mailer, insert) tracked only in this app. It is never a Shopify product or inventory item.
 *
 * @property string $name
 * @property string $unit
 * @property int|null $low_stock_threshold
 * @property int|null $reorder_target
 * @property bool $active
 */
#[Fillable(['store_id', 'name', 'name_key', 'unit', 'low_stock_threshold', 'reorder_target', 'active'])]
class PackagingMaterial extends Model
{
    /** @use HasFactory<PackagingMaterialFactory> */
    use BelongsToStore, HasFactory;

    public static function nameKey(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    /** @return HasMany<PackagingEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(PackagingEntry::class);
    }

    public function isLow(int $balance): bool
    {
        return $this->low_stock_threshold !== null && $balance <= $this->low_stock_threshold;
    }

    /** Units needed to reach the target once stock is at or below the threshold; null when no suggestion applies. */
    public function reorderSuggestion(int $balance): ?int
    {
        if (! $this->active || ! $this->isLow($balance) || $this->reorder_target === null || $this->reorder_target <= $balance) {
            return null;
        }

        return $this->reorder_target - $balance;
    }

    protected function casts(): array
    {
        return ['low_stock_threshold' => 'integer', 'reorder_target' => 'integer', 'active' => 'boolean'];
    }
}
