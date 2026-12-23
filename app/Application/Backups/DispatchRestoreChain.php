<?php

namespace App\Application\Backups;

use App\Jobs\CreateRestoreSafetyBackup;
use App\Jobs\EnterRestoreMaintenance;
use App\Jobs\FinishBackupRestore;
use App\Jobs\RestoreBackupDatabase;
use App\Jobs\RestoreBackupFiles;
use App\Jobs\VerifyRestoreArchive;
use Illuminate\Support\Facades\Bus;

/**
 * Dispatches the admin restore as a chain of phase jobs on the dedicated restore queue. The same chain is used
 * for a new restore and for a resume: each phase skips itself when its checkpoint is already recorded.
 */
class DispatchRestoreChain
{
    public function handle(string $operationId): void
    {
        Bus::chain([
            new VerifyRestoreArchive($operationId),
            new CreateRestoreSafetyBackup($operationId),
            new EnterRestoreMaintenance($operationId),
            new RestoreBackupDatabase($operationId),
            new RestoreBackupFiles($operationId),
            new FinishBackupRestore($operationId),
        ])->onConnection('restore')->onQueue('restore')->dispatch();
    }
}
