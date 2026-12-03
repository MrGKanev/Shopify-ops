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

    /** @return HasMany<PackagingLocationLevel, $this> */
    public function locationLevels(): HasMany
    {
        return $this->hasMany(PackagingLocationLevel::class);
    }

    /** The location's own threshold when it has one, otherwise the material's default. */
    public function thresholdFor(string $location): ?int
    {
        $level = $this->locationLevels->firstWhere('location', $location);

        return $level === null ? $this->low_stock_threshold : $level->low_stock_threshold;
    }

    public function targetFor(string $location): ?int
    {
        $level = $this->locationLevels->firstWhere('location', $location);

        return $level === null ? $this->reorder_target : $level->reorder_target;
    }

    public function isLow(string $location, int $balance): bool
    {
        $threshold = $this->thresholdFor($location);

        return $this->active && $threshold !== null && $balance <= $threshold;
    }

    /** Units needed to reach the target once stock is at or below the threshold; null when no suggestion applies. */
    public function reorderSuggestion(string $location, int $balance): ?int
    {
        $target = $this->targetFor($location);
        if (! $this->isLow($location, $balance) || $target === null || $target <= $balance) {
            return null;
        }

        return $target - $balance;
    }

    protected function casts(): array
    {
        return ['low_stock_threshold' => 'integer', 'reorder_target' => 'integer', 'active' => 'boolean'];
    }
}
