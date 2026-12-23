<?php

namespace App\Jobs;

use App\Application\Backups\RestoreOperationStore;
use App\Application\Backups\VerifyBackupArchive;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Phase 2: creates and verifies the pre-restore safety backup. On resume the recorded safety backup is
 * re-verified against its recorded checksum and never created again (a second one would capture the
 * half-restored state instead of the original data).
 */
class CreateRestoreSafetyBackup extends RestoreBackupPhase
{
    public function step(): string
    {
        return 'safety_backup';
    }

    public function handle(RestoreOperationStore $operations, VerifyBackupArchive $verifier): void
    {
        $this->runPhase($operations, function (array $operation) use ($operations, $verifier): void {
            $recorded = RestoreOperationStore::checkpointOf($operation, 'safety_backup');
            if (is_array($recorded)) {
                $verification = $verifier->handle((string) $recorded['path']);
                if ($verification->status !== 'verified' || ! hash_equals((string) $recorded['checksum'], (string) $verification->checksum)) {
                    throw new RuntimeException('The recorded pre-restore safety backup is missing or changed.');
                }

                return;
            }

            $disk = Storage::disk('backups');
            $folder = (string) config('backup.backup.name');
            $existingArchives = $disk->allFiles($folder);
            if (Artisan::call('backup:run', ['--isolated' => true, '--disable-notifications' => true]) !== 0) {
                throw new RuntimeException('The pre-restore safety backup could not be created.');
            }

            $newArchives = array_values(array_diff($disk->allFiles($folder), $existingArchives));
            if ($newArchives === []) {
                throw new RuntimeException('The pre-restore safety backup was not found.');
            }
            usort($newArchives, fn (string $left, string $right): int => $disk->lastModified($right) <=> $disk->lastModified($left));
            $safetyPath = $newArchives[0];
            $verification = $verifier->handle($safetyPath);
            if ($verification->status !== 'verified' || ! is_string($verification->checksum)) {
                throw new RuntimeException('The pre-restore safety backup failed verification.');
            }

            $operations->update($this->operationId, ['safety_backup' => $safetyPath]);
            $operations->checkpoint($this->operationId, 'safety_backup', ['path' => $safetyPath, 'checksum' => $verification->checksum]);
        });
    }
}
