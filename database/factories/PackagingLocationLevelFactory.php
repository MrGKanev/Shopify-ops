<?php

namespace Database\Factories;

use App\Models\PackagingLocationLevel;
use App\Models\PackagingMaterial;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PackagingLocationLevel>
 */
class PackagingLocationLevelFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['packaging_material_id' => PackagingMaterial::factory(), 'location' => 'Warehouse', 'low_stock_threshold' => 10, 'reorder_target' => 50];
    }
}
