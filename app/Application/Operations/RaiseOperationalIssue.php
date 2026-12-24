<?php

namespace App\Application\Operations;

use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\OperationalIssue;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates, refreshes, reopens, and auto-resolves store-scoped operational issues.
 *
 * Every detector (audits, anomalies, delivery watch, webhooks) records issues through this
 * class so reopen and occurrence rules stay identical across sources.
 */
class RaiseOperationalIssue
{
    public static function fingerprint(string $sourceTool, string $reference): string
    {
        return hash('sha256', $sourceTool.'|'.$reference);
    }

    /**
     * Record a new sighting of an issue.
     *
     * A resolved issue is reopened. An ignored issue is reopened only when `$reopenIgnored` is true.
     * In-progress issues keep their status. With `$countOncePerDay`, repeated sightings within a day
     * refresh the issue without increasing its occurrence count.
     *
     * @param  array{source_tool: string, fingerprint: string, title: string, priority: IssuePriority|string, reference?: string|null, payload?: array<string, mixed>|null}  $attributes
     */
    public function handle(Store $store, array $attributes, bool $reopenIgnored = true, bool $countOncePerDay = false): OperationalIssue
    {
        try {
            return DB::transaction(function () use ($store, $attributes, $reopenIgnored, $countOncePerDay): OperationalIssue {
                $issue = $store->operationalIssues()->lockForUpdate()->firstOrNew(['fingerprint' => $attributes['fingerprint']]);
                $reopenedStatuses = $reopenIgnored ? [IssueStatus::Resolved, IssueStatus::Ignored] : [IssueStatus::Resolved];
                $isNew = ! $issue->exists;
                $reopened = ! $isNew && in_array($issue->status, $reopenedStatuses, true);
                $isNewOccurrence = $isNew || ! $countOncePerDay || $issue->last_seen_at->lt(now()->subDay());
                $issue->fill([
                    ...$attributes,
                    'priority' => $issue->escalated_at && ! $reopened ? IssuePriority::Urgent : $attributes['priority'],
                    'status' => $isNew || $reopened ? IssueStatus::Open : $issue->status,
                    'occurrences' => $isNew ? 1 : $issue->occurrences + (int) $isNewOccurrence,
                    'first_seen_at' => $issue->first_seen_at ?? now(),
                    'last_seen_at' => now(),
                ]);
                if ($isNew || $reopened) {
                    $issue->fill(['opened_at' => now(), 'resolved_at' => null, 'escalated_at' => null, 'reminder_at' => null]);
                    if ($reopened) {
                        $issue->fill(['due_date' => null, 'waiting_reason' => null, 'checklist' => array_map(fn (array $item): array => ['text' => $item['text'], 'done' => false], $issue->checklist ?? [])]);
                    }
                }
                $issue->save();
                if ($isNew || $reopened) {
                    $issue->recordEntry($isNew ? 'opened' : 'reopened');
                    app(ApplyIssueWorkflow::class)->assign($issue);
                }

                return $issue;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->handle($store, $attributes, $reopenIgnored, $countOncePerDay);
        }
    }

    /**
     * Resolve open or in-progress issues from one source that were not seen in the latest scan.
     *
     * @param  list<string>  $activeFingerprints
     */
    public function resolveStale(Store $store, string $sourceTool, array $activeFingerprints): int
    {
        $count = 0;
        $store->operationalIssues()
            ->where('source_tool', $sourceTool)
            ->whereIn('status', IssueStatus::active())
            ->when($activeFingerprints !== [], fn ($query) => $query->whereNotIn('fingerprint', $activeFingerprints))
            ->chunkById(100, function ($issues) use (&$count): void {
                foreach ($issues as $issue) {
                    $this->resolve($issue);
                    $count++;
                }
            });

        return $count;
    }

    /** @param array<string, mixed> $attributes */
    public function update(OperationalIssue $issue, array $attributes, ?User $author = null, ?string $expectedRevision = null): OperationalIssue
    {
        return DB::transaction(function () use ($issue, $attributes, $author, $expectedRevision): OperationalIssue {
            $issue = OperationalIssue::query()->lockForUpdate()->findOrFail($issue->id);
            if ($expectedRevision !== null && $issue->revision() !== $expectedRevision) {
                throw ValidationException::withMessages(['expected_revision' => __('This case changed. Reload it before saving.')]);
            }
            $previous = $issue->status;
            $issue->fill($attributes);
            $transition = $previous !== $issue->status;
            $reopened = $transition && ! $previous->isActive() && $issue->status->isActive();
            if ($transition) {
                $issue->resolved_at = $issue->status === IssueStatus::Resolved ? now() : null;
                if ($reopened) {
                    $issue->opened_at = now();
                    $issue->escalated_at = null;
                    if (! array_key_exists('due_date', $attributes)) {
                        $issue->due_date = null;
                    }
                }
            }
            if (! $issue->status->isActive()) {
                $issue->reminder_at = null;
            }
            $changes = array_intersect_key($issue->getDirty(), array_flip(['status', 'priority', 'owner_user_id', 'due_date', 'resolution_note', 'waiting_reason', 'reminder_at', 'checklist']));
            $issue->save();
            if ($changes !== []) {
                $kind = $transition && $issue->status === IssueStatus::Resolved ? 'resolved' : ($transition && ! $previous->isActive() && $issue->status->isActive() ? 'reopened' : 'updated');
                $issue->recordEntry($kind, [
                    'author_user_id' => $author?->id,
                    'body' => $kind === 'resolved' || array_key_exists('resolution_note', $changes) ? $issue->resolution_note : null,
                    'metadata' => ['changes' => array_intersect_key($issue->attributesToArray(), $changes), 'previous_status' => $previous->value],
                    'duration_seconds' => $kind === 'resolved' && $issue->opened_at !== null ? max(0, (int) $issue->opened_at->diffInSeconds(now())) : null,
                ]);
            }

            if ($reopened) {
                app(ApplyIssueWorkflow::class)->assign($issue);
            }

            return $issue;
        });
    }

    public function resolve(OperationalIssue $issue): void
    {
        DB::transaction(function () use ($issue): void {
            $issue = OperationalIssue::query()->lockForUpdate()->findOrFail($issue->id);
            if ($issue->status->isActive()) {
                $this->update($issue, ['status' => IssueStatus::Resolved]);
            }
        });
    }
}
