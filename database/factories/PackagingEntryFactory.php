<?php

namespace Database\Factories;

use App\Models\PackagingEntry;
use App\Models\PackagingMaterial;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PackagingEntry>
 */
class PackagingEntryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'packaging_material_id' => PackagingMaterial::factory(),
            'store_id' => fn (array $attributes): int => PackagingMaterial::query()->findOrFail($attributes['packaging_material_id'])->store_id,
            'location' => 'Warehouse',
            'type' => PackagingEntry::OPENING,
            'quantity' => 100,
            'counted_quantity' => 100,
            'occurred_on' => today(),
        ];
    }
}
