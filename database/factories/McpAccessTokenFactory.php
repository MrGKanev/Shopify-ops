<?php

namespace Database\Factories;

use App\Models\McpAccessToken;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<McpAccessToken> */
class McpAccessTokenFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['store_id' => Store::factory(), 'user_id' => User::factory()->operator(), 'name' => 'Test client', 'token_hash' => hash('sha256', fake()->unique()->uuid()), 'can_write' => false, 'expires_at' => now()->addDays(30)];
    }
}
