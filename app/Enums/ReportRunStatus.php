<?php

namespace App\Enums;

/**
 * Lifecycle of a queued report execution (report_runs.status).
 */
enum ReportRunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /**
     * Statuses of a run that has not finished yet.
     *
     * @return list<self>
     */
    public static function pending(): array
    {
        return [self::Queued, self::Running];
    }

    public function isPending(): bool
    {
        return in_array($this, self::pending(), true);
    }
}
