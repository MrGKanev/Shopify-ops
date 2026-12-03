<?php

namespace App\Models;

use Database\Factories\PackagingLocationLevelFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One location's own threshold and reorder target for a material. Together they replace the material's defaults.
 *
 * @property string $location
 * @property int|null $low_stock_threshold
 * @property int|null $reorder_target
 */
#[Fillable(['packaging_material_id', 'location', 'low_stock_threshold', 'reorder_target'])]
class PackagingLocationLevel extends Model
{
    /** @use HasFactory<PackagingLocationLevelFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return ['low_stock_threshold' => 'integer', 'reorder_target' => 'integer'];
    }
}
