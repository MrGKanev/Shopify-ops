<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property list<array{tool: string, rows: int, summary?: array<string, mixed>, snapshot_url?: string}> $sections
 */
#[Fillable(['report_digest_execution_id', 'recipient_key', 'recipient', 'sections', 'status', 'retry_at', 'started_at'])]
class ReportDigestDelivery extends Model
{
    /** @return BelongsTo<ReportDigestExecution, $this> */
    public function execution(): BelongsTo
    {
        return $this->belongsTo(ReportDigestExecution::class, 'report_digest_execution_id');
    }

    protected function casts(): array
    {
        return ['recipient' => 'encrypted', 'sections' => 'encrypted:array', 'retry_at' => 'immutable_datetime'];
    }
}
