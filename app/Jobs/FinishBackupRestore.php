<?php

namespace App\Jobs;

use App\Application\Backups\RestoreOperationStore;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Phase 6: leaves maintenance mode, marks the operation completed, releases the restore lease and removes the
 * archive workspace. `up` also runs on a resume after maintenance_off was recorded whenever the application is
 * down again, so a completed restore never leaves the site in maintenance mode.
 */
class FinishBackupRestore extends RestoreBackupPhase
{
    public function step(): string
    {
        return 'maintenance_off';
    }

    public function handle(RestoreOperationStore $operations): void
    {
        $this->runPhase($operations, function (array $operation) use ($operations): void {
            $database = RestoreOperationStore::checkpointOf($operation, 'database_restored');
            $files = RestoreOperationStore::checkpointOf($operation, 'files_restored');
            if (! is_array($database) || ! is_array($files) || (int) $files['restored'] < (int) $files['total']) {
                throw new RuntimeException('The restore cannot finish before the database and all files are restored.');
            }

            $maintenanceOffRecorded = RestoreOperationStore::checkpointOf($operation, 'maintenance_off') !== null;
            if (! $maintenanceOffRecorded || app()->isDownForMaintenance()) {
                if (Artisan::call('up') !== 0) {
                    throw new RuntimeException('The application could not leave maintenance mode.');
                }
                $operations->checkpoint($this->operationId, 'maintenance_off', now()->toIso8601String());
            }

            $operations->update($this->operationId, [
                'status' => 'completed',
                'current_step' => null,
                'failed_step' => null,
                'error' => null,
                'maintenance_required' => false,
                'result' => ['database_dump' => $database['dump'], 'restored_files' => (int) $files['restored']],
                'finished_at' => now()->toIso8601String(),
            ]);
            $operations->releaseLease($this->operationId);
            $operations->deleteWorkspace($this->operationId);

            Log::notice('Backup restored from the administration panel.', [
                'operation_id' => $this->operationId,
                'path' => $operation['path'] ?? null,
                'safety_backup' => $operation['safety_backup'] ?? null,
                'requested_by' => $operation['requested_by'] ?? null,
            ]);
        });
    }
}
