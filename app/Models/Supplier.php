<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Database\Factories\SupplierFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $name
 * @property int $lead_time_days
 * @property int $safety_days
 * @property int $cover_days
 */
#[Fillable(['store_id', 'name', 'name_key', 'lead_time_days', 'safety_days', 'cover_days'])]
class Supplier extends Model
{
    /** @use HasFactory<SupplierFactory> */
    use BelongsToStore, HasFactory;

    public static function nameKey(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    /** @return HasMany<ReplenishmentItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ReplenishmentItem::class);
    }

    protected function casts(): array
    {
        return ['lead_time_days' => 'integer', 'safety_days' => 'integer', 'cover_days' => 'integer'];
    }
}
