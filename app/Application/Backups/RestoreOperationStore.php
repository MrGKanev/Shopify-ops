<?php

namespace App\Application\Backups;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;

/**
 * Persists admin restore operations in storage/app/backup-operations/{id}.json (outside the database being
 * restored), together with their checkpoints, the per-operation archive workspace and the restore lease.
 *
 * Two locks keep restores exclusive across a chain of queued jobs:
 *  - the lease (restore.lease) names the one operation whose chain may run; it is claimed before dispatch,
 *    held between jobs and released when the operation completes or fails. A lease whose operation stopped
 *    reporting progress for longer than the restore queue retry_after is treated as stale and can be taken over;
 *  - restore.lock is flock()ed while a phase executes, so two workers never run restore code at the same time.
 */
class RestoreOperationStore
{
    /** @var list<string> */
    private const ACTIVE_STATUSES = ['queued', 'running'];

    public function directory(): string
    {
        $directory = storage_path('app/backup-operations');
        File::ensureDirectoryExists($directory, 0700);

        return $directory;
    }

    /** @return array<string,mixed>|null */
    public function find(string $operationId): ?array
    {
        $path = $this->path($operationId);
        if (! File::exists($path)) {
            return null;
        }

        $operation = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);

        return is_array($operation) ? $operation : null;
    }

    /**
     * @param  array<string,mixed>  $attributes
     * @return array<string,mixed>
     */
    public function create(string $operationId, array $attributes): array
    {
        $operation = ['id' => $operationId, 'checkpoints' => [], ...$attributes, 'heartbeat_at' => now()->toIso8601String()];
        $this->write($operationId, $operation);

        return $operation;
    }

    /**
     * @param  array<string,mixed>  $changes
     * @return array<string,mixed>
     */
    public function update(string $operationId, array $changes): array
    {
        $current = $this->find($operationId) ?? throw new RuntimeException('The restore operation no longer exists.');
        $operation = [...$current, ...$changes, 'heartbeat_at' => now()->toIso8601String()];
        $this->write($operationId, $operation);

        return $operation;
    }

    /** @return array<string,mixed> */
    public function checkpoint(string $operationId, string $step, mixed $value = true): array
    {
        $current = $this->find($operationId) ?? throw new RuntimeException('The restore operation no longer exists.');
        $checkpoints = is_array($current['checkpoints'] ?? null) ? $current['checkpoints'] : [];
        $checkpoints[$step] = $value;

        return $this->update($operationId, ['checkpoints' => $checkpoints]);
    }

    /** @param array<string,mixed> $operation */
    public static function checkpointOf(array $operation, string $step): mixed
    {
        return is_array($operation['checkpoints'] ?? null) ? ($operation['checkpoints'][$step] ?? null) : null;
    }

    /**
     * The most recently requested operations, newest first.
     *
     * @return list<array<string,mixed>>
     */
    public function recent(int $limit): array
    {
        $operations = [];
        foreach (File::files($this->directory()) as $file) {
            $operationId = $file->getBasename('.json');
            if ($file->getExtension() !== 'json' || preg_match('/^[A-Za-z0-9-]{1,64}$/', $operationId) !== 1) {
                continue;
            }
            $operation = $this->find($operationId);
            if ($operation !== null && isset($operation['id'], $operation['path'], $operation['status'])) {
                $operations[] = $operation;
            }
        }

        usort($operations, fn (array $left, array $right): int => strcmp((string) ($right['requested_at'] ?? ''), (string) ($left['requested_at'] ?? '')));

        return array_slice($operations, 0, $limit);
    }

    /**
     * True while the operation's chain is queued or running and still reporting progress.
     *
     * @param  array<string,mixed>  $operation
     */
    public function isActive(array $operation): bool
    {
        return in_array($operation['status'] ?? null, self::ACTIVE_STATUSES, true) && ! $this->isStale($operation);
    }

    /** @param array<string,mixed> $operation */
    public function isStale(array $operation): bool
    {
        if (! in_array($operation['status'] ?? null, self::ACTIVE_STATUSES, true)) {
            return false;
        }

        $heartbeat = $operation['heartbeat_at'] ?? $operation['requested_at'] ?? null;
        $staleAfter = (int) config('queue.connections.restore.retry_after') + 60;

        return ! is_string($heartbeat) || Carbon::parse($heartbeat)->addSeconds($staleAfter)->isPast();
    }

    /**
     * A failed (or stalled) operation that recorded at least one checkpoint can be continued.
     *
     * @param  array<string,mixed>  $operation
     */
    public function isResumable(array $operation): bool
    {
        $stopped = ($operation['status'] ?? null) === 'failed' || $this->isStale($operation);

        return $stopped && is_array($operation['checkpoints'] ?? null) && $operation['checkpoints'] !== [];
    }

    public function workspace(string $operationId): string
    {
        $workspace = $this->directory().'/'.$this->safeId($operationId);
        File::ensureDirectoryExists($workspace, 0700);

        return $workspace;
    }

    public function deleteWorkspace(string $operationId): void
    {
        File::deleteDirectory($this->directory().'/'.$this->safeId($operationId));
    }

    /**
     * Claims the restore lease for an operation; refuses while another operation is still active.
     */
    public function claimLease(string $operationId): bool
    {
        return $this->withLeaseFile(function ($handle) use ($operationId): bool {
            $holder = $this->leaseHolderFrom($handle);
            if ($holder !== null && $holder !== $operationId) {
                $holderOperation = $this->find($holder);
                if ($holderOperation !== null && $this->isActive($holderOperation)) {
                    return false;
                }
            }

            $this->writeLease($handle, $operationId);

            return true;
        });
    }

    public function holdsLease(string $operationId): bool
    {
        return $this->withLeaseFile(fn ($handle): bool => $this->leaseHolderFrom($handle) === $operationId);
    }

    public function releaseLease(string $operationId): void
    {
        $this->withLeaseFile(function ($handle) use ($operationId): void {
            if ($this->leaseHolderFrom($handle) === $operationId) {
                $this->writeLease($handle, '');
            }
        });
    }

    /**
     * Runs a restore phase while holding the process-wide restore flock.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    public function exclusively(callable $callback): mixed
    {
        $lock = fopen($this->directory().'/restore.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }

            throw new RuntimeException('Another restore is already running.');
        }

        try {
            return $callback();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @template TResult
     *
     * @param  callable(resource): TResult  $callback
     * @return TResult
     */
    private function withLeaseFile(callable $callback): mixed
    {
        $leasePath = $this->directory().'/restore.lease';
        $handle = fopen($leasePath, 'c+');
        if ($handle === false || ! flock($handle, LOCK_EX)) {
            throw new RuntimeException('The restore lease could not be opened.');
        }
        chmod($leasePath, 0600);

        try {
            return $callback($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @param resource $handle */
    private function leaseHolderFrom($handle): ?string
    {
        rewind($handle);
        $holder = trim((string) stream_get_contents($handle));

        return $holder === '' ? null : $holder;
    }

    /** @param resource $handle */
    private function writeLease($handle, string $operationId): void
    {
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, $operationId);
        fflush($handle);
    }

    /** @param array<string,mixed> $operation */
    private function write(string $operationId, array $operation): void
    {
        $path = $this->path($operationId);
        File::put($path, json_encode($operation, JSON_THROW_ON_ERROR), true);
        chmod($path, 0600);
    }

    private function path(string $operationId): string
    {
        return $this->directory().'/'.$this->safeId($operationId).'.json';
    }

    private function safeId(string $operationId): string
    {
        if (preg_match('/^[A-Za-z0-9-]{1,64}$/', $operationId) !== 1) {
            throw new InvalidArgumentException('Invalid restore operation id.');
        }

        return $operationId;
    }
}
