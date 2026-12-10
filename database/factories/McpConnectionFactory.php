<?php

namespace Database\Factories;

use App\Models\McpConnection;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<McpConnection> */
class McpConnectionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['store_id' => Store::factory(), 'user_id' => User::factory()->operator(), 'provider' => 'klaviyo', 'account' => null, 'allow_writes' => false, 'credentials' => null];
    }
}
