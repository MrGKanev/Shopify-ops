<?php

namespace Database\Factories;

use App\Models\DriftReview;
use App\Models\Store;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DriftReview>
 */
class DriftReviewFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['store_id' => Store::factory(), 'order_number' => (string) fake()->unique()->numberBetween(1000, 99999), 'fingerprint' => hash('sha256', fake()->uuid()), 'user_id' => null];
    }
}
