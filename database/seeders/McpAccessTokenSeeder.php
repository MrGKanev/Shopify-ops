<?php

namespace Database\Seeders;

use App\Models\McpAccessToken;
use Illuminate\Database\Seeder;

class McpAccessTokenSeeder extends Seeder
{
    public function run(): void
    {
        McpAccessToken::factory()->create();
    }
}
