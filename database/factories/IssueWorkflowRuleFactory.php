<?php

namespace Database\Factories;

use App\Models\IssueWorkflowRule;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<IssueWorkflowRule> */
class IssueWorkflowRuleFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['store_id' => Store::factory(), 'source_tool' => 'run_audit', 'owner_user_id' => null, 'due_days' => 1, 'escalation_hours' => 24, 'escalation_user_id' => User::factory()->admin(), 'enabled' => false];
    }
}
