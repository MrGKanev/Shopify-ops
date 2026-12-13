<?php

namespace App\Models;

use Database\Factories\PackageMeasurementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $weight_g
 * @property int $length_mm
 * @property int $width_mm
 * @property int $height_mm
 */
#[Fillable(['packing_session_id', 'user_id', 'generation', 'submission_id', 'package_number', 'package_type', 'weight_g', 'length_mm', 'width_mm', 'height_mm'])]
class PackageMeasurement extends Model
{
    /** @use HasFactory<PackageMeasurementFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return ['generation' => 'integer', 'package_number' => 'integer', 'weight_g' => 'integer',
            'length_mm' => 'integer', 'width_mm' => 'integer', 'height_mm' => 'integer'];
    }
}
