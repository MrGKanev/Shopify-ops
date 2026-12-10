<?php

namespace Database\Factories;

use App\Models\IssueEntry;
use App\Models\OperationalIssue;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<IssueEntry> */
class IssueEntryFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['operational_issue_id' => OperationalIssue::factory(), 'store_id' => fn (array $attributes): int => OperationalIssue::query()->findOrFail($attributes['operational_issue_id'])->store_id, 'kind' => 'comment', 'body' => fake()->sentence()];
    }
}
