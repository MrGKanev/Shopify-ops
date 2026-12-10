<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Database\Factories\IssueEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['store_id', 'operational_issue_id', 'author_user_id', 'kind', 'body', 'metadata', 'duration_seconds'])]
class IssueEntry extends Model
{
    /** @use HasFactory<IssueEntryFactory> */
    use BelongsToStore, HasFactory;

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    /** @return BelongsTo<OperationalIssue, $this> */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(OperationalIssue::class, 'operational_issue_id');
    }

    protected function casts(): array
    {
        return ['metadata' => 'array', 'duration_seconds' => 'integer'];
    }
}
