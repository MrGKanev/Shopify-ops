<?php

namespace App\Console\Commands;

use App\Application\Operations\ApplyIssueWorkflow;
use App\Enums\IssueStatus;
use App\Models\OperationalIssue;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

class ProcessIssueWorkflows extends Command
{
    protected $signature = 'operations:process-issue-workflows';

    protected $description = 'Deliver issue reminders and escalate unresolved cases using store rules.';

    public function handle(ApplyIssueWorkflow $workflows): int
    {
        $failures = 0;
        OperationalIssue::query()->whereIn('status', IssueStatus::active())
            ->where(function (Builder $query): void {
                $query->where('reminder_at', '<=', now())
                    ->orWhere(function (Builder $query): void {
                        $query->whereNull('escalated_at')->whereHas('store.issueWorkflowRules', fn (Builder $rules) => $rules->where('enabled', true)->whereColumn('issue_workflow_rules.source_tool', 'operational_issues.source_tool'));
                    });
            })
            ->chunkById(100, function ($issues) use ($workflows, &$failures): void {
                foreach ($issues as $issue) {
                    try {
                        $workflows->process($issue);
                    } catch (Throwable $exception) {
                        $failures++;
                        report($exception);
                    }
                }
            });

        if ($failures > 0) {
            $this->error("{$failures} issue workflow(s) failed.");
        }

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
