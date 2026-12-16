<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\LocalOperationsOverview;
use App\IssueStatus;
use App\Models\OperationalIssue;
use App\Models\Store;
use App\Models\User;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class OperationsBriefingTool extends Tool
{
    protected string $description = 'Get a general store briefing in one call without arguments. Includes the last seven store-local calendar days of shipment, package, return and Klaviyo evidence, the current active and overdue case workload, and your archive refresh checkpoints. Reads local records only.';

    public function handle(
        LocalOperationsOverviewTool $overviewTool,
        LocalOperationsOverview $overview,
        ArchiveRefreshStatusTool $refreshTool,
        ArchiveRefreshState $states,
    ): Response {
        $store = request()->attributes->get('activeStore');
        $operator = request()->user();
        abort_unless($store instanceof Store && $operator instanceof User, 401);

        return Response::json($this->report($store, $operator, $overviewTool, $overview, $refreshTool, $states));
    }

    /** @return array<string,mixed> */
    public function report(
        Store $store,
        User $operator,
        LocalOperationsOverviewTool $overviewTool,
        LocalOperationsOverview $overview,
        ArchiveRefreshStatusTool $refreshTool,
        ArchiveRefreshState $states,
    ): array {
        $today = today($store->shopTimezone());
        $active = $store->operationalIssues()->whereIn('status', IssueStatus::active());
        $overdue = (clone $active)->where('due_date', '<', $today->toDateString());
        $examples = (clone $overdue)->orderBy('due_date')->orderBy('id')->limit(5)
            ->get(['id', 'title', 'reference', 'source_tool', 'priority', 'due_date']);

        return [
            'operations' => $overviewTool->report($overview, $store, $operator, $today->copy()->subDays(6), $today),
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
                'profiles' => $refreshTool->profiles($states, $store, $operator->id, includeAttempts: false),
            ],
        ];
    }
}
