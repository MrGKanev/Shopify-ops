<?php

namespace Database\Factories;

use App\Models\OrderObservation;
use App\Models\Store;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderObservation>
 */
class OrderObservationFactory extends Factory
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
            'order_number' => '1001',
            'shopify_id' => '1001',
            'source' => 'shopify_lookup',
            'source_key' => fake()->unique()->sha256(),
            'first_observed_at' => now(),
            'observed_at' => now(),
            'summary' => ['financial_status' => 'paid'],
        ];
    }
}
