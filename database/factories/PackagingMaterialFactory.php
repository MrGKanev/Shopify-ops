<?php

namespace Database\Factories;

use App\Models\PackagingMaterial;
use App\Models\Store;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PackagingMaterial>
 */
class PackagingMaterialFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = 'Box '.fake()->unique()->bothify('??-###');

        return ['store_id' => Store::factory(), 'name' => $name, 'name_key' => PackagingMaterial::nameKey($name), 'unit' => 'pcs', 'low_stock_threshold' => null, 'reorder_target' => null, 'active' => true];
    }
}
