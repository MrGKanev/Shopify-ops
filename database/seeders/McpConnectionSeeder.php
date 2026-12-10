<?php

namespace Database\Seeders;

use App\Models\McpConnection;
use Illuminate\Database\Seeder;

class McpConnectionSeeder extends Seeder
{
    public function run(): void
    {
        McpConnection::factory()->create();
    }
}
