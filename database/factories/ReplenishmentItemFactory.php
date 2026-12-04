<?php

namespace Database\Factories;

use App\Models\ReplenishmentItem;
use App\Models\Store;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReplenishmentItem>
 */
class ReplenishmentItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $sku = 'SKU-'.fake()->unique()->numerify('####');

        return ['store_id' => Store::factory(), 'supplier_id' => fn (array $attributes) => Supplier::factory()->state(['store_id' => $attributes['store_id']]), 'sku' => $sku, 'sku_key' => fn (array $attributes): string => ReplenishmentItem::skuKey($attributes['sku'])];
    }
}
