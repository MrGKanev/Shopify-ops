<?php

namespace Database\Factories;

use App\Models\PackageMeasurement;
use App\Models\PackingSession;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PackageMeasurement>
 */
class PackageMeasurementFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'packing_session_id' => PackingSession::factory(),
            'generation' => 1,
            'submission_id' => fake()->uuid(),
            'package_number' => 1,
            'weight_g' => 500,
            'length_mm' => 300,
            'width_mm' => 200,
            'height_mm' => 100,
        ];
    }
}
