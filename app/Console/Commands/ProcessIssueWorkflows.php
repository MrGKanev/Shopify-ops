<?php

namespace App\Console\Commands;

use App\Application\Operations\ApplyIssueWorkflow;
use App\IssueStatus;
use App\Models\OperationalIssue;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class ProcessIssueWorkflows extends Command
{
    protected $signature = 'operations:process-issue-workflows';

    protected $description = 'Deliver issue reminders and escalate unresolved cases using store rules.';

    public function handle(ApplyIssueWorkflow $workflows): int
    {
        OperationalIssue::query()->whereIn('status', IssueStatus::active())
            ->where(function (Builder $query): void {
                $query->where('reminder_at', '<=', now())
                    ->orWhere(function (Builder $query): void {
                        $query->whereNull('escalated_at')->whereHas('store.issueWorkflowRules', fn (Builder $rules) => $rules->where('enabled', true)->whereColumn('issue_workflow_rules.source_tool', 'operational_issues.source_tool'));
                    });
            })
            ->chunkById(100, function ($issues) use ($workflows): void {
                foreach ($issues as $issue) {
                    $workflows->process($issue);
                }
            });

        return self::SUCCESS;
    }
}
