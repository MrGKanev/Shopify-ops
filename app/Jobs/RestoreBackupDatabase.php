<?php

namespace App\Jobs;

use App\Application\Backups\RestoreBackupArchive;
use App\Application\Backups\RestoreOperationStore;
use RuntimeException;

/**
 * Phase 4: replaces the database from the archive's dump. Skipped on resume once database_restored is recorded.
 */
class RestoreBackupDatabase extends RestoreBackupPhase
{
    public function step(): string
    {
        return 'database';
    }

    public function handle(RestoreOperationStore $operations, RestoreBackupArchive $restorer): void
    {
        $this->runPhase($operations, function (array $operation) use ($operations, $restorer): void {
            if (RestoreOperationStore::checkpointOf($operation, 'database_restored') !== null) {
                return;
            }
            if (RestoreOperationStore::checkpointOf($operation, 'maintenance_on') === null) {
                throw new RuntimeException('The database cannot be restored before maintenance mode is enabled.');
            }

            $workspace = $operations->workspace($this->operationId);
            $archive = $workspace.'/archive.zip';
            $restorer->downloadVerifiedArchive((string) $operation['path'], (string) $operation['checksum'], $archive);
            $databaseDump = $restorer->restoreDatabase($archive, $workspace);

            $operations->checkpoint($this->operationId, 'database_restored', ['dump' => $databaseDump, 'at' => now()->toIso8601String()]);
        });
    }
}
