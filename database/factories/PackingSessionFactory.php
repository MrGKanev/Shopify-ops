<?php

namespace Database\Factories;

use App\Models\PackingSession;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PackingSession> */
class PackingSessionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['store_id' => Store::factory(), 'created_by' => User::factory()->operator(), 'order_number' => '#'.fake()->unique()->numberBetween(1000, 99999), 'order_gid' => 'gid://shopify/Order/'.fake()->unique()->numberBetween(1000, 99999), 'fingerprint' => fake()->sha256(), 'lines' => [['key' => 'gid://shopify/ProductVariant/1', 'sku' => 'TEE', 'barcode' => '000123', 'name' => 'Tee', 'quantity' => 2, 'scanned' => 0]], 'status' => 'packing', 'generation' => 1, 'scan_tokens' => []];
    }
}
