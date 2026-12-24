<?php

namespace App\Application\Operations;

use App\Enums\IssuePriority;
use App\Models\OperationalIssue;
use App\Models\User;
use App\Notifications\IssueAttention;
use Illuminate\Support\Facades\DB;

class ApplyIssueWorkflow
{
    /**
     * Applies the store's owner and due date rule; the owner is notified only after the assignment is committed.
     */
    public function assign(OperationalIssue $issue): void
    {
        $rule = $issue->store()->firstOrFail()->issueWorkflowRules()->where('source_tool', $issue->source_tool)->where('enabled', true)->first();
        if ($rule === null) {
            return;
        }
        $owner = $this->recipient($issue, $rule->owner_user_id);
        DB::transaction(function () use ($issue, $owner, $rule): void {
            $issue->update([
                'owner_user_id' => $issue->owner_user_id ?? $owner?->id,
                'due_date' => $issue->due_date ?? ($issue->opened_at ?? $issue->first_seen_at)->copy()->timezone($issue->store()->firstOrFail()->shopTimezone())->addDays($rule->due_days)->toDateString(),
            ]);
            $issue->recordEntry('assigned', ['metadata' => ['owner_user_id' => $issue->owner_user_id, 'due_date' => $issue->due_date?->toDateString()]]);
        });
        if ($owner !== null && $issue->owner_user_id === $owner->id) {
            $owner->notify(new IssueAttention($issue, 'Assigned to you'));
        }
    }

    /**
     * Sends a due reminder and escalates an overdue issue. A reminder whose owner no longer has access is cleared,
     * so the issue is not selected again on every run.
     */
    public function process(OperationalIssue $issue): void
    {
        DB::transaction(function () use ($issue): void {
            $issue = OperationalIssue::query()->lockForUpdate()->findOrFail($issue->id);
            if (! $issue->status->isActive()) {
                return;
            }
            if ($issue->reminder_at !== null && $issue->reminder_at->lte(now())) {
                $owner = $this->recipient($issue, $issue->owner_user_id);
                if ($owner !== null) {
                    $owner->notify(new IssueAttention($issue, 'Reminder'));
                    $issue->update(['reminder_at' => null]);
                    $issue->recordEntry('reminder');
                } else {
                    $issue->update(['reminder_at' => null]);
                }
            }
            $rule = $issue->store()->firstOrFail()->issueWorkflowRules()->where('source_tool', $issue->source_tool)->where('enabled', true)->first();
            if ($rule === null || $issue->escalated_at !== null
                || ($issue->opened_at ?? $issue->first_seen_at)->copy()->addHours($rule->escalation_hours)->gt(now())) {
                return;
            }
            $recipient = $this->recipient($issue, $rule->escalation_user_id);
            if ($recipient === null) {
                return;
            }
            $issue->update(['priority' => IssuePriority::Urgent, 'escalated_at' => now()]);
            $issue->recordEntry('escalated', ['metadata' => ['recipient_user_id' => $recipient->id]]);
            $recipient->notify(new IssueAttention($issue, 'Escalated'));
        });
    }

    private function recipient(OperationalIssue $issue, ?int $id): ?User
    {
        return $id === null ? null : $issue->store()->firstOrFail()->users()->whereKey($id)->whereIn('role', ['operator', 'admin'])->first();
    }
}
