<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Database\Factories\InboundStockFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Stock ordered from a supplier and entered by hand. It never changes Shopify inventory.
 *
 * @property string $sku
 * @property int $quantity
 * @property Carbon $expected_on
 * @property Carbon|null $received_at
 */
#[Fillable(['store_id', 'sku', 'quantity', 'expected_on', 'received_at'])]
class InboundStock extends Model
{
    /** @use HasFactory<InboundStockFactory> */
    use BelongsToStore, HasFactory;

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'expected_on' => 'date', 'received_at' => 'datetime'];
    }
}
