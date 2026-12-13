<?php

namespace Database\Factories;

use App\Models\Store;
use App\Models\WarehouseReceipt;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WarehouseReceipt>
 */
class WarehouseReceiptFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'store_id' => Store::factory(),
            'reference' => fake()->unique()->uuid(),
            'return_gid' => 'gid://shopify/Return/100',
            'fulfillment_line_gid' => 'gid://shopify/FulfillmentLineItem/200',
            'location_gid' => 'gid://shopify/Location/300',
            'quantity' => 1,
        ];
    }
}
