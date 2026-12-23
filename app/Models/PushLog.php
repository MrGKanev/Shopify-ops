<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use App\Models\Concerns\HasOrderNumberDigits;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['store_id', 'order_number', 'shopify_id', 'shipstation_order_id', 'pushed_at', 'status', 'error_category', 'payload_hash', 'payload_snapshot'])]
#[Hidden(['payload_snapshot'])]
class PushLog extends Model
{
    use BelongsToStore, HasOrderNumberDigits;

    protected function casts(): array
    {
        return ['pushed_at' => 'datetime', 'payload_snapshot' => 'encrypted:array'];
    }
}
