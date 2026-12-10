<?php

namespace Database\Seeders;

use App\Models\PackingSession;
use Illuminate\Database\Seeder;

class PackingSessionSeeder extends Seeder
{
    public function run(): void
    {
        PackingSession::factory()->create();
    }
}
