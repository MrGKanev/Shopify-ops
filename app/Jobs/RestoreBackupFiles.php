<?php

namespace App\Jobs;

use App\Application\Backups\RestoreBackupArchive;
use App\Application\Backups\RestoreOperationStore;
use RuntimeException;

/**
 * Phase 5: restores application files in time-boxed batches. Progress is checkpointed as files_restored
 * {restored, total}; when the batch budget runs out the job queues itself again right after itself in the
 * chain, and a resumed chain continues from the recorded count (rewriting a file is harmless).
 */
class RestoreBackupFiles extends RestoreBackupPhase
{
    /** Seconds of file restoring per job before the rest is handed to the next job in the chain. */
    public int $batchSeconds = 600;

    /** Progress is checkpointed after this many files (and at the end of each batch). */
    private const CHECKPOINT_EVERY = 50;

    public function step(): string
    {
        return 'files';
    }

    public function handle(RestoreOperationStore $operations, RestoreBackupArchive $restorer): void
    {
        $this->runPhase($operations, function (array $operation) use ($operations, $restorer): void {
            $progress = RestoreOperationStore::checkpointOf($operation, 'files_restored');
            $restored = is_array($progress) ? (int) $progress['restored'] : 0;
            if (is_array($progress) && $restored >= (int) $progress['total']) {
                return;
            }
            if (RestoreOperationStore::checkpointOf($operation, 'database_restored') === null) {
                throw new RuntimeException('Application files cannot be restored before the database.');
            }

            $archive = $operations->workspace($this->operationId).'/archive.zip';
            $restorer->downloadVerifiedArchive((string) $operation['path'], (string) $operation['checksum'], $archive);
            $total = $restorer->applicationFileCount($archive);
            $deadline = hrtime(true) + $this->batchSeconds * 1_000_000_000;

            $restored = $restorer->restoreApplicationFiles(
                $archive,
                $restored,
                shouldStop: fn (): bool => hrtime(true) >= $deadline,
                progress: function (int $count) use ($operations, $total): void {
                    if ($count % self::CHECKPOINT_EVERY === 0) {
                        $operations->checkpoint($this->operationId, 'files_restored', ['restored' => $count, 'total' => $total]);
                    }
                },
            );
            $operations->checkpoint($this->operationId, 'files_restored', ['restored' => $restored, 'total' => $total]);

            if ($restored < $total) {
                $this->prependToChain(new self($this->operationId));
            }
        });
    }
}
