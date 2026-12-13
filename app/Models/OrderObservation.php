<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Database\Factories\OrderObservationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['store_id', 'order_number', 'shopify_id', 'source', 'source_key', 'first_observed_at', 'observed_at', 'summary'])]
class OrderObservation extends Model
{
    /** @use HasFactory<OrderObservationFactory> */
    use BelongsToStore, HasFactory;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['first_observed_at' => 'datetime', 'observed_at' => 'datetime', 'summary' => 'encrypted:array'];
    }
}
