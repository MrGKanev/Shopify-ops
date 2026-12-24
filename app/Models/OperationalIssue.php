<?php

namespace App\Models;

use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Concerns\BelongsToStore;
use Database\Factories\OperationalIssueFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['store_id', 'owner_user_id', 'source_tool', 'fingerprint', 'title', 'reference', 'status', 'priority', 'occurrences', 'first_seen_at', 'last_seen_at', 'resolved_at', 'due_date', 'resolution_note', 'payload', 'opened_at', 'escalated_at', 'waiting_reason', 'reminder_at', 'checklist'])]
class OperationalIssue extends Model
{
    /** @use HasFactory<OperationalIssueFactory> */
    use BelongsToStore, HasFactory;

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /** @return HasMany<IssueEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(IssueEntry::class);
    }

    /** @param array<string, mixed> $attributes */
    public function recordEntry(string $kind, array $attributes = []): IssueEntry
    {
        return $this->entries()->create(['store_id' => $this->store_id, 'kind' => $kind, ...$attributes]);
    }

    public function revision(): string
    {
        return hash('sha256', json_encode($this->only(['status', 'priority', 'owner_user_id', 'due_date', 'waiting_reason', 'reminder_at', 'checklist', 'resolution_note', 'occurrences', 'last_seen_at', 'opened_at', 'resolved_at', 'source_tool', 'title', 'reference', 'payload']), JSON_THROW_ON_ERROR));
    }

    protected function casts(): array
    {
        return [
            'status' => IssueStatus::class,
            'priority' => IssuePriority::class,
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
            'due_date' => 'date',
            'payload' => 'array',
            'opened_at' => 'datetime',
            'escalated_at' => 'datetime',
            'reminder_at' => 'datetime',
            'checklist' => 'array',
        ];
    }
}
