<?php

namespace App\Http\Controllers\Admin;

use App\Application\Backups\DispatchRestoreChain;
use App\Application\Backups\RestoreBackupArchive;
use App\Application\Backups\RestoreOperationStore;
use App\Http\Controllers\Controller;
use App\Models\BackupVerification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class BackupController extends Controller
{
    public function index(RestoreOperationStore $operationStore): View
    {
        $disk = Storage::disk('backups');
        $folder = (string) config('backup.backup.name');

        $backups = collect($disk->allFiles($folder))
            ->map(fn (string $path): array => [
                'path' => $path,
                'name' => basename($path),
                'size' => $disk->size($path),
                'lastModified' => Carbon::createFromTimestamp($disk->lastModified($path)),
            ])
            ->sortByDesc('lastModified')
            ->values();
        $latestVerifications = $backups->isEmpty()
            ? collect()
            : BackupVerification::query()
                ->whereIn('path', $backups->pluck('path'))
                ->latest('verified_at')
                ->get()
                ->unique('path')
                ->keyBy('path');

        $operations = collect($operationStore->recent(5))
            ->map(fn (array $operation): array => [...$operation, 'resumable' => $operationStore->isResumable($operation)]);

        return view('admin.backups', compact('backups', 'latestVerifications', 'operations'));
    }

    public function download(string $path): StreamedResponse
    {
        $disk = Storage::disk('backups');
        $folder = (string) config('backup.backup.name');

        abort_unless(in_array($path, $disk->allFiles($folder), true), 404);

        return $disk->download($path);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate(['scope' => ['required', 'in:database,full']]);
        $arguments = ['--isolated' => true, '--disable-notifications' => true];
        if ($validated['scope'] === 'database') {
            $arguments['--only-db'] = true;
        }

        if (Artisan::call('backup:run', $arguments) !== 0) {
            return back()->withErrors(['backup' => __('The backup could not be created. See the application log for details.')]);
        }

        activity('administration')->causedBy($request->user())->withProperties(['scope' => $validated['scope']])->log('manual_backup_created');

        return back()->with('status', $validated['scope'] === 'database' ? __('The database backup was created.') : __('The full backup was created.'));
    }

    public function restore(Request $request, RestoreOperationStore $operations, DispatchRestoreChain $dispatchRestore): RedirectResponse
    {
        $validated = $request->validate([
            'path' => ['required', 'string', 'max:255'],
            'confirmation' => ['required', 'string', 'max:255'],
        ]);
        $disk = Storage::disk('backups');
        $folder = (string) config('backup.backup.name');
        $path = $validated['path'];

        abort_unless(in_array($path, $disk->allFiles($folder), true), 404);

        if (! hash_equals(basename($path), $validated['confirmation'])) {
            throw ValidationException::withMessages(['confirmation' => 'Type the exact backup name to confirm the restore.']);
        }

        $verification = BackupVerification::query()->where('path', $path)->latest('verified_at')->first();
        if ($verification?->status !== 'verified' || ! is_string($verification->checksum)) {
            throw ValidationException::withMessages(['restore' => 'Verify the backup successfully with the “Verify restore” button first.']);
        }

        $operationId = (string) Str::uuid();
        if (! $operations->claimLease($operationId)) {
            throw ValidationException::withMessages(['restore' => 'Another restore is still running. Wait for it to finish.']);
        }

        $operations->create($operationId, [
            'path' => $path,
            'checksum' => $verification->checksum,
            'status' => 'queued',
            'requested_by' => $this->authenticatedUser($request)->name,
            'requested_at' => now()->toIso8601String(),
        ]);
        $this->dispatchOrReleaseLease($operations, $dispatchRestore, $operationId);

        return back()->with('status', __('The restore has started. Reload the page to see its status.'));
    }

    /**
     * Continues a failed restore chain from its last recorded checkpoint.
     */
    public function resume(Request $request, RestoreOperationStore $operations, RestoreBackupArchive $archives, DispatchRestoreChain $dispatchRestore): RedirectResponse
    {
        $validated = $request->validate([
            'operation' => ['required', 'uuid'],
            'confirmation' => ['required', 'string', 'max:255'],
        ]);
        $operation = $operations->find($validated['operation']);
        abort_if($operation === null, 404);
        $operationId = (string) $operation['id'];
        $path = (string) $operation['path'];

        if (! hash_equals(basename($path), $validated['confirmation'])) {
            throw ValidationException::withMessages(['confirmation' => 'Type the exact backup name to confirm resuming the restore.']);
        }
        if (($operation['status'] ?? null) === 'completed') {
            throw ValidationException::withMessages(['restore' => 'This restore has already finished.']);
        }
        if (! $operations->isResumable($operation)) {
            throw ValidationException::withMessages(['restore' => 'This restore cannot be resumed. Start a new restore.']);
        }
        $checksum = $operation['checksum'] ?? null;
        if (! is_string($checksum) || ! hash_equals($checksum, (string) $archives->checksum($path))) {
            throw ValidationException::withMessages(['restore' => 'The backup is missing or differs from the approved one. Upload the same file again to continue.']);
        }
        if (! $operations->claimLease($operationId)) {
            throw ValidationException::withMessages(['restore' => 'Another restore is still running. Wait for it to finish.']);
        }

        $operations->update($operationId, [
            'status' => 'queued',
            'error' => null,
            'failed_step' => null,
            'finished_at' => null,
            'resumed_by' => $this->authenticatedUser($request)->name,
            'resumed_at' => now()->toIso8601String(),
            'resume_count' => (int) ($operation['resume_count'] ?? 0) + 1,
        ]);
        $this->dispatchOrReleaseLease($operations, $dispatchRestore, $operationId);

        return back()->with('status', __('The restore continues from the last completed step. Reload the page to see its status.'));
    }

    /**
     * Queues the restore chain. When the queue rejects it, the operation is marked failed and the lease released
     * at once, so the next attempt is not blocked until the operation goes stale.
     *
     * @throws ValidationException
     */
    private function dispatchOrReleaseLease(RestoreOperationStore $operations, DispatchRestoreChain $dispatchRestore, string $operationId): void
    {
        try {
            $dispatchRestore->handle($operationId);
        } catch (Throwable $exception) {
            report($exception);
            $operations->update($operationId, [
                'status' => 'failed',
                'failed_step' => null,
                'error' => 'The restore chain could not be queued: '.$exception->getMessage(),
                'finished_at' => now()->toIso8601String(),
            ]);
            $operations->releaseLease($operationId);

            throw ValidationException::withMessages(['restore' => __('The restore could not be queued. Check the Redis connection and try again.')]);
        }
    }
}
