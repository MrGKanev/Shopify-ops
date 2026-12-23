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
            return back()->withErrors(['backup' => __('Backup-ът не можа да бъде създаден. Виж application log за подробности.')]);
        }

        activity('administration')->causedBy($request->user())->withProperties(['scope' => $validated['scope']])->log('manual_backup_created');

        return back()->with('status', $validated['scope'] === 'database' ? 'Database backup-ът е създаден.' : 'Пълният backup е създаден.');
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
            throw ValidationException::withMessages(['confirmation' => 'Въведи точното име на архива, за да потвърдиш restore-а.']);
        }

        $verification = BackupVerification::query()->where('path', $path)->latest('verified_at')->first();
        if ($verification?->status !== 'verified' || ! is_string($verification->checksum)) {
            throw ValidationException::withMessages(['restore' => 'Първо провери архива успешно от бутона „Verify restore“.']);
        }

        $operationId = (string) Str::uuid();
        if (! $operations->claimLease($operationId)) {
            throw ValidationException::withMessages(['restore' => 'Друг restore все още работи. Изчакай го да приключи.']);
        }

        $operations->create($operationId, [
            'path' => $path,
            'checksum' => $verification->checksum,
            'status' => 'queued',
            'requested_by' => $this->authenticatedUser($request)->name,
            'requested_at' => now()->toIso8601String(),
        ]);
        $dispatchRestore->handle($operationId);

        return back()->with('status', __('Restore-ът е стартиран. Презареди страницата, за да видиш статуса.'));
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
            throw ValidationException::withMessages(['confirmation' => 'Въведи точното име на архива, за да потвърдиш продължаването на restore-а.']);
        }
        if (($operation['status'] ?? null) === 'completed') {
            throw ValidationException::withMessages(['restore' => 'Този restore вече е завършен.']);
        }
        if (! $operations->isResumable($operation)) {
            throw ValidationException::withMessages(['restore' => 'Този restore не може да бъде продължен. Стартирай нов restore.']);
        }
        $checksum = $operation['checksum'] ?? null;
        if (! is_string($checksum) || ! hash_equals($checksum, (string) $archives->checksum($path))) {
            throw ValidationException::withMessages(['restore' => 'Архивът липсва или е различен от одобрения. Качи същия файл отново, за да продължиш.']);
        }
        if (! $operations->claimLease($operationId)) {
            throw ValidationException::withMessages(['restore' => 'Друг restore все още работи. Изчакай го да приключи.']);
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
        $dispatchRestore->handle($operationId);

        return back()->with('status', __('Restore-ът продължава от последната завършена стъпка. Презареди страницата, за да видиш статуса.'));
    }
}
