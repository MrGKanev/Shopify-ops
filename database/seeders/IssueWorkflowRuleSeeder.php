<?php

namespace Database\Seeders;

use App\Models\IssueWorkflowRule;
use Illuminate\Database\Seeder;

class IssueWorkflowRuleSeeder extends Seeder
{
    public function run(): void
    {
        IssueWorkflowRule::factory()->create();
    }
}
