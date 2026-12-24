<?php

namespace App\Application\Reports;

use App\Enums\IssueStatus;
use App\Models\OperationalIssue;
use App\Models\Store;
use App\Models\User;

/**
 * One-call store briefing: the last seven store-local days of operations, the case workload and archive refresh checkpoints.
 */
class LoadOperationsBriefing
{
    public function __construct(private readonly SummarizeLocalOperations $operations) {}

    /**
     * @param  list<array<string,mixed>>  $archiveProfiles  The operator's archive refresh checkpoints, without attempts.
     * @return array<string,mixed>
     */
    public function handle(Store $store, User $operator, array $archiveProfiles): array
    {
        $today = today($store->shopTimezone());
        $active = $store->operationalIssues()->whereIn('status', IssueStatus::active());
        $overdue = (clone $active)->where('due_date', '<', $today->toDateString());
        $examples = (clone $overdue)->orderBy('due_date')->orderBy('id')->limit(5)
            ->get(['id', 'title', 'reference', 'source_tool', 'priority', 'due_date']);

        return [
            'operations' => $this->operations->handle($store, $operator, $today->copy()->subDays(6), $today),
            'case_workload' => [
                'as_of_date' => $today->toDateString(),
                'active_count' => $active->count(),
                'overdue_count' => $overdue->count(),
                'overdue_examples' => $examples->map(fn (OperationalIssue $issue): array => [
                    ...$issue->only(['id', 'title', 'reference', 'source_tool', 'priority']),
                    'due_date' => $issue->due_date?->toDateString(),
                    'path' => route('operational-issues.show', $issue, absolute: false),
                ])->all(),
            ],
            'archive_refresh' => [
                'profiles' => $archiveProfiles,
            ],
        ];
    }
}
