<?php

namespace App\Jobs;

use App\Application\Backups\RestoreOperationStore;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * One phase of the resumable admin restore chain (see DispatchRestoreChain). Every phase records a checkpoint
 * in the operation file when it finishes and skips its work when that checkpoint already exists, so a failed
 * chain can be dispatched again and continue from the last completed step.
 *
 * Phases run on the dedicated "restore" connection/queue, whose Horizon supervisor has force => true so they
 * keep running after the chain has put the application into maintenance mode.
 */
abstract class RestoreBackupPhase implements ShouldQueue
{
    use Queueable;

    /** A phase is never retried automatically; the administrator resumes the chain after a failure. */
    public int $tries = 1;

    /** Below the restore supervisor timeout (3600 s), which is below the restore queue retry_after (3660 s). */
    public int $timeout = 3540;

    public bool $failOnTimeout = true;

    public function __construct(public string $operationId)
    {
        $this->onConnection('restore');
        $this->onQueue('restore');
    }

    /** The step name recorded as failed_step when this phase fails. */
    abstract public function step(): string;

    /**
     * Runs the phase body under the process-wide restore lock after checking this operation holds the lease.
     *
     * @param  callable(array<string,mixed>): void  $phase
     */
    protected function runPhase(RestoreOperationStore $operations, callable $phase): void
    {
        $operations->exclusively(function () use ($operations, $phase): void {
            if (! $operations->holdsLease($this->operationId)) {
                throw new RuntimeException('Another restore is already running.');
            }

            $operation = $operations->update($this->operationId, ['status' => 'running', 'current_step' => $this->step()]);
            $phase($operation);
        });
    }

    /**
     * Runs on a fresh instance when the phase throws, times out or the worker dies, and stops the chain.
     */
    public function failed(?Throwable $exception): void
    {
        $operations = app(RestoreOperationStore::class);
        $operation = $operations->find($this->operationId);
        if ($operation === null || ($operation['status'] ?? null) === 'completed') {
            return;
        }

        $maintenanceRequired = (bool) ($operation['maintenance_required'] ?? false) || app()->isDownForMaintenance();
        $operations->update($this->operationId, [
            'status' => 'failed',
            'failed_step' => $this->step(),
            'error' => $exception?->getMessage() ?? 'The restore job stopped unexpectedly.',
            'maintenance_required' => $maintenanceRequired,
            'finished_at' => now()->toIso8601String(),
        ]);
        $operations->releaseLease($this->operationId);

        Log::critical('Backup restore from the administration panel failed.', [
            'operation_id' => $this->operationId,
            'path' => $operation['path'] ?? null,
            'failed_step' => $this->step(),
            'requested_by' => $operation['requested_by'] ?? null,
            'maintenance_required' => $maintenanceRequired,
            'exception' => $exception,
        ]);
    }
}
