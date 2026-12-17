<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property list<array{tool: string, rows: int, summary?: array<string, mixed>, snapshot_url?: string}> $sections
 */
#[Fillable(['store_id', 'report_run_id', 'day', 'revision', 'status', 'sections', 'retry_at'])]
class ReportDigestExecution extends Model
{
    use BelongsToStore;

    /** @return BelongsTo<ReportRun, $this> */
    public function reportRun(): BelongsTo
    {
        return $this->belongsTo(ReportRun::class);
    }

    protected function casts(): array
    {
        return ['revision' => 'integer', 'report_run_id' => 'integer', 'sections' => 'encrypted:array', 'retry_at' => 'immutable_datetime'];
    }
}
