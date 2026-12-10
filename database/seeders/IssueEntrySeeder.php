<?php

namespace Database\Seeders;

use App\Models\IssueEntry;
use Illuminate\Database\Seeder;

class IssueEntrySeeder extends Seeder
{
    public function run(): void
    {
        IssueEntry::factory()->create();
    }
}
