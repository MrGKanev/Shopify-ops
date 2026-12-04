<?php

namespace Database\Factories;

use App\Models\InboundStock;
use App\Models\Store;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InboundStock>
 */
class InboundStockFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['store_id' => Store::factory(), 'sku' => 'SKU-1', 'quantity' => 10, 'expected_on' => now()->addDays(3)->toDateString()];
    }
}
