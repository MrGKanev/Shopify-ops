<?php

namespace Database\Factories;

use App\Models\McpCatalogObservation;
use App\Models\McpConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<McpCatalogObservation>
 */
class McpCatalogObservationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'mcp_connection_id' => McpConnection::factory()->state(['provider' => 'shopify_catalog']),
            'shop' => 'example',
            'product_id' => 'gid://shopify/Product/101',
            'scope_hash' => fake()->sha256(),
            'version_hash' => fake()->sha256(),
            'summary' => ['title' => 'Example product', 'variants' => []],
            'first_observed_at' => now(),
            'observed_at' => now(),
        ];
    }
}
