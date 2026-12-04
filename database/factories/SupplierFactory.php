<?php

namespace Database\Factories;

use App\Models\Store;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Supplier>
 */
class SupplierFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = 'Supplier '.fake()->unique()->numerify('####');

        return ['store_id' => Store::factory(), 'name' => $name, 'name_key' => Supplier::nameKey($name), 'lead_time_days' => 10, 'safety_days' => 5, 'cover_days' => 30];
    }
}
