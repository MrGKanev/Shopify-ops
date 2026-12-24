<?php

namespace App\Jobs;

use App\Application\Notifications\ReportDigestOutbox;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Builds and sends the operational digest email for one outbox execution once its report run has finished.
 */
class BuildOperationalDigestEmail implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = 600;

    public function __construct(public int $reportRunId, public int $digestExecutionId, public int $digestRevision) {}

    public function uniqueId(): string
    {
        return 'operational-digest:'.$this->reportRunId;
    }

    public function handle(ReportDigestOutbox $outbox): void
    {
        $outbox->build($this->digestExecutionId, $this->digestRevision, $this->reportRunId);
    }

    public function failed(?Throwable $exception): void
    {
        app(ReportDigestOutbox::class)->buildFailed($this->digestExecutionId, $this->digestRevision, $this->reportRunId);
    }
}
