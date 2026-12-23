<?php

namespace App\Jobs;

use App\Application\Backups\RestoreOperationStore;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

/**
 * Phase 3: puts the application into maintenance mode. maintenance_required is written before `down`, so a crash
 * in between still tells the administrator to check it. On resume the phase is skipped only while the application
 * is still down; if someone brought it back up, maintenance mode is entered again before the data is replaced.
 * Once maintenance_off is recorded the data is already restored, so the phase never takes the site down again.
 */
class EnterRestoreMaintenance extends RestoreBackupPhase
{
    public function step(): string
    {
        return 'maintenance_on';
    }

    public function handle(RestoreOperationStore $operations): void
    {
        $this->runPhase($operations, function (array $operation) use ($operations): void {
            if (RestoreOperationStore::checkpointOf($operation, 'maintenance_off') !== null) {
                return;
            }

            if (RestoreOperationStore::checkpointOf($operation, 'maintenance_on') !== null && app()->isDownForMaintenance()) {
                return;
            }

            $operations->update($this->operationId, ['maintenance_required' => true]);
            if (! app()->isDownForMaintenance() && Artisan::call('down', ['--retry' => 60]) !== 0) {
                throw new RuntimeException('The application could not be placed in maintenance mode.');
            }

            $operations->checkpoint($this->operationId, 'maintenance_on', now()->toIso8601String());
        });
    }
}
