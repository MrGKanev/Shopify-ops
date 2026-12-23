<?php

namespace App\Jobs;

use App\Application\Backups\RestoreOperationStore;
use App\Application\Backups\VerifyBackupArchive;
use RuntimeException;

/**
 * Phase 1: verifies the selected archive and that its checksum still equals the administrator-approved one.
 */
class VerifyRestoreArchive extends RestoreBackupPhase
{
    public function step(): string
    {
        return 'verify';
    }

    public function handle(RestoreOperationStore $operations, VerifyBackupArchive $verifier): void
    {
        $this->runPhase($operations, function (array $operation) use ($operations, $verifier): void {
            if (RestoreOperationStore::checkpointOf($operation, 'verified') !== null) {
                return;
            }

            $operations->update($this->operationId, ['started_at' => $operation['started_at'] ?? now()->toIso8601String()]);
            $verification = $verifier->handle((string) $operation['path']);
            if ($verification->status !== 'verified' || ! hash_equals((string) $operation['checksum'], (string) $verification->checksum)) {
                if ($verification->status === 'verified') {
                    $verification->update(['status' => 'failed', 'error' => 'The archive checksum changed after the administrator approved it.']);
                }

                throw new RuntimeException('The selected backup changed or failed verification.');
            }

            $operations->checkpoint($this->operationId, 'verified', now()->toIso8601String());
        });
    }
}
