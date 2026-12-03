<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Database\Factories\DriftReviewFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An operator's note that one order's drift difference was reviewed. It applies only while the difference keeps the same fingerprint.
 *
 * @property string $order_number
 * @property string $fingerprint
 */
#[Fillable(['store_id', 'order_number', 'fingerprint', 'user_id'])]
class DriftReview extends Model
{
    /** @use HasFactory<DriftReviewFactory> */
    use BelongsToStore, HasFactory;
}
