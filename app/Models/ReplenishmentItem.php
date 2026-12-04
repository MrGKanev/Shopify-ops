<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Database\Factories\ReplenishmentItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ordering inputs for one exact SKU. Empty day values fall back to the supplier's.
 *
 * @property string $sku
 * @property int|null $minimum_quantity
 * @property int|null $case_pack
 * @property int|null $lead_time_days
 * @property int|null $safety_days
 * @property int|null $cover_days
 * @property-read Supplier $supplier
 */
#[Fillable(['store_id', 'supplier_id', 'sku', 'sku_key', 'minimum_quantity', 'case_pack', 'lead_time_days', 'safety_days', 'cover_days'])]
class ReplenishmentItem extends Model
{
    /** @use HasFactory<ReplenishmentItemFactory> */
    use BelongsToStore, HasFactory;

    /** SKUs are case-sensitive, while some database collations are not. */
    public static function skuKey(string $sku): string
    {
        return hash('sha256', $sku);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    protected function casts(): array
    {
        return ['minimum_quantity' => 'integer', 'case_pack' => 'integer', 'lead_time_days' => 'integer', 'safety_days' => 'integer', 'cover_days' => 'integer'];
    }
}
