<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Database\Factories\WarehouseReceiptFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['store_id', 'user_id', 'reverses_id', 'reference', 'return_gid', 'fulfillment_line_gid', 'location_gid', 'quantity'])]
class WarehouseReceipt extends Model
{
    /** @use HasFactory<WarehouseReceiptFactory> */
    use BelongsToStore, HasFactory;

    protected function casts(): array
    {
        return ['quantity' => 'integer'];
    }

    /** @return HasOne<WarehouseReceipt, $this> */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_id');
    }
}
