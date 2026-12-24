<?php

namespace Tests\Feature\Application\Backups;

use App\Application\Backups\RestoreOperationStore;
use App\Application\Backups\VerifyBackupArchive;
use App\Jobs\CreateRestoreSafetyBackup;
use App\Jobs\EnterRestoreMaintenance;
use App\Jobs\FinishBackupRestore;
use App\Jobs\RestoreBackupDatabase;
use App\Jobs\RestoreBackupFiles;
use App\Jobs\RestoreBackupPhase;
use App\Jobs\VerifyRestoreArchive;
use App\Models\BackupVerification;
use App\Models\User;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class RestoreBackupJobTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const OPERATION = 'test-operation';

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/backup-operations'));

        parent::tearDown();
    }

    public function test_the_chain_restores_the_archive_and_records_a_checkpoint_after_every_phase(): void
    {
        User::factory()->create(['email' => 'before-restore@example.com']);
        Storage::fake('backups');
        Storage::fake('local');
        [$path, $checksum] = $this->createArchive([
            'db-dumps/sqlite-database.sql' => 'DELETE FROM users;',
            'storage/app/private/reports/one.csv' => 'one',
            'storage/app/private/reports/two.csv' => 'two',
        ]);
        $safetyPath = $this->folder().'/safety.zip';
        $this->mockVerifier([$path => $checksum, $safetyPath => hash('sha256', 'safety')]);
        Artisan::shouldReceive('call')->once()->with('backup:run', ['--isolated' => true, '--disable-notifications' => true])->andReturnUsing(function () use ($safetyPath): int {
            Storage::disk('backups')->put($safetyPath, 'safety');

            return 0;
        });
        Artisan::shouldReceive('call')->once()->with('down', ['--retry' => 60])->andReturn(0);
        Artisan::shouldReceive('call')->once()->with('up')->andReturn(0);
        $this->createOperation($path, $checksum);

        $this->runPhase(new VerifyRestoreArchive(self::OPERATION));
        $this->assertSame(['verified'], array_keys($this->operation()['checkpoints']));
        $this->runPhase(new CreateRestoreSafetyBackup(self::OPERATION));
        $this->assertSame(['path' => $safetyPath, 'checksum' => hash('sha256', 'safety')], $this->operation()['checkpoints']['safety_backup']);
        $this->runPhase(new EnterRestoreMaintenance(self::OPERATION));
        $this->assertTrue($this->operation()['maintenance_required']);
        $this->assertArrayHasKey('maintenance_on', $this->operation()['checkpoints']);
        $this->runPhase(new RestoreBackupDatabase(self::OPERATION));
        $this->assertSame('db-dumps/sqlite-database.sql', $this->operation()['checkpoints']['database_restored']['dump']);
        $this->assertDatabaseMissing('users', ['email' => 'before-restore@example.com']);
        $this->runPhase(new RestoreBackupFiles(self::OPERATION));
        $this->assertSame(['restored' => 2, 'total' => 2], $this->operation()['checkpoints']['files_restored']);
        $this->runPhase(new FinishBackupRestore(self::OPERATION));

        $operation = $this->operation();
        $this->assertSame('completed', $operation['status']);
        $this->assertArrayHasKey('maintenance_off', $operation['checkpoints']);
        $this->assertFalse($operation['maintenance_required']);
        $this->assertSame($safetyPath, $operation['safety_backup']);
        $this->assertSame(['database_dump' => 'db-dumps/sqlite-database.sql', 'restored_files' => 2], $operation['result']);
        $this->assertSame('two', Storage::disk('local')->get('reports/two.csv'));
        $this->assertFalse(app(RestoreOperationStore::class)->holdsLease(self::OPERATION));
        $this->assertDirectoryDoesNotExist(storage_path('app/backup-operations/'.self::OPERATION));
    }

    public function test_a_resumed_chain_skips_completed_phases_and_continues_files_from_the_recorded_count(): void
    {
        $user = User::factory()->create();
        Storage::fake('backups');
        Storage::fake('local');
        [$path, $checksum] = $this->createArchive([
            'db-dumps/sqlite-database.sql' => 'DELETE FROM users;',
            'storage/app/private/reports/one.csv' => 'one',
            'storage/app/private/reports/two.csv' => 'two',
        ]);
        $safetyPath = $this->folder().'/safety.zip';
        Storage::disk('backups')->put($safetyPath, 'safety');
        $this->mockVerifier([$safetyPath => hash('sha256', 'safety')]);
        Artisan::shouldReceive('call')->with('backup:run', \Mockery::any())->never();
        Artisan::shouldReceive('call')->once()->with('down', ['--retry' => 60])->andReturn(0);
        Artisan::shouldReceive('call')->once()->with('up')->andReturn(0);
        $this->createOperation($path, $checksum, [
            'verified' => now()->toIso8601String(),
            'safety_backup' => ['path' => $safetyPath, 'checksum' => hash('sha256', 'safety')],
            'maintenance_on' => now()->toIso8601String(),
            'database_restored' => ['dump' => 'db-dumps/sqlite-database.sql'],
            'files_restored' => ['restored' => 1, 'total' => 2],
        ], status: 'failed');

        foreach ($this->chain() as $phase) {
            $this->runPhase($phase);
        }

        $this->assertModelExists($user);
        Storage::disk('local')->assertMissing('reports/one.csv');
        $this->assertSame('two', Storage::disk('local')->get('reports/two.csv'));
        $this->assertSame('completed', $this->operation()['status']);
        $this->assertSame(2, $this->operation()['result']['restored_files']);
    }

    public function test_a_resume_after_maintenance_off_never_takes_the_site_down_again(): void
    {
        $this->createOperation($this->folder().'/target.zip', 'checksum', [
            'maintenance_on' => true,
            'maintenance_off' => true,
        ]);
        Artisan::shouldReceive('call')->never();

        $this->runPhase(new EnterRestoreMaintenance(self::OPERATION));

        $this->assertSame('running', $this->operation()['status']);
    }

    public function test_the_restore_stops_without_a_maintenance_checkpoint_when_the_site_cannot_be_taken_down(): void
    {
        $this->createOperation($this->folder().'/target.zip', 'checksum');
        Artisan::shouldReceive('call')->once()->with('down', ['--retry' => 60])->andReturn(1);

        try {
            $this->runPhase(new EnterRestoreMaintenance(self::OPERATION));
            $this->fail('The restore continued while the site was still up.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The application could not be placed in maintenance mode.', $exception->getMessage());
        }

        $this->assertNull(RestoreOperationStore::checkpointOf($this->operation(), 'maintenance_on'));
    }

    public function test_finish_leaves_maintenance_mode_when_the_site_is_down_even_after_maintenance_off_was_recorded(): void
    {
        $this->createOperation($this->folder().'/target.zip', 'checksum', [
            'maintenance_on' => true,
            'database_restored' => ['dump' => 'db-dumps/sqlite-database.sql'],
            'files_restored' => ['restored' => 2, 'total' => 2],
            'maintenance_off' => true,
        ], status: 'failed');
        $this->fakeMaintenanceMode(active: true);
        Artisan::shouldReceive('call')->once()->with('up')->andReturn(0);

        $this->runPhase(new FinishBackupRestore(self::OPERATION));

        $this->assertSame('completed', $this->operation()['status']);
    }

    public function test_finish_skips_up_when_maintenance_off_is_recorded_and_the_site_is_up(): void
    {
        $this->createOperation($this->folder().'/target.zip', 'checksum', [
            'database_restored' => ['dump' => 'db-dumps/sqlite-database.sql'],
            'files_restored' => ['restored' => 2, 'total' => 2],
            'maintenance_off' => true,
        ], status: 'failed');
        Artisan::shouldReceive('call')->never();

        $this->runPhase(new FinishBackupRestore(self::OPERATION));

        $this->assertSame('completed', $this->operation()['status']);
    }

    public function test_a_resume_never_replaces_a_changed_safety_backup(): void
    {
        Storage::fake('backups');
        $safetyPath = $this->folder().'/safety.zip';
        $this->mockVerifier([$safetyPath => hash('sha256', 'different')]);
        Artisan::shouldReceive('call')->never();
        $this->createOperation($this->folder().'/target.zip', 'checksum', [
            'verified' => now()->toIso8601String(),
            'safety_backup' => ['path' => $safetyPath, 'checksum' => hash('sha256', 'safety')],
        ]);

        $this->expectExceptionMessage('The recorded pre-restore safety backup is missing or changed.');

        $this->runPhase(new CreateRestoreSafetyBackup(self::OPERATION));
    }

    public function test_the_file_phase_continues_in_another_job_when_its_batch_time_runs_out(): void
    {
        Storage::fake('backups');
        Storage::fake('local');
        [$path, $checksum] = $this->createArchive([
            'db-dumps/sqlite-database.sql' => 'SELECT 1;',
            'storage/app/private/one.csv' => 'one',
            'storage/app/private/two.csv' => 'two',
        ]);
        $this->createOperation($path, $checksum, ['maintenance_on' => true, 'database_restored' => ['dump' => 'db-dumps/sqlite-database.sql']]);
        $job = new RestoreBackupFiles(self::OPERATION);
        $job->batchSeconds = 0;

        $this->runPhase($job);

        $this->assertSame(['restored' => 1, 'total' => 2], $this->operation()['checkpoints']['files_restored']);
        Storage::disk('local')->assertExists('one.csv');
        Storage::disk('local')->assertMissing('two.csv');
        $job->assertHasChain([new RestoreBackupFiles(self::OPERATION)]);
    }

    public function test_a_phase_rejects_an_archive_that_changed_since_it_was_approved(): void
    {
        Storage::fake('backups');
        [$path] = $this->createArchive(['db-dumps/sqlite-database.sql' => 'DELETE FROM users;']);
        $this->createOperation($path, str_repeat('0', 64), ['maintenance_on' => true]);

        $this->expectExceptionMessage('The backup archive changed after it was verified.');

        $this->runPhase(new RestoreBackupDatabase(self::OPERATION));
    }

    public function test_the_verify_phase_marks_a_verification_failed_when_the_checksum_changed(): void
    {
        Storage::fake('backups');
        $path = $this->folder().'/target.zip';
        $verification = BackupVerification::factory()->create(['path' => $path, 'status' => 'verified', 'checksum' => hash('sha256', 'replaced')]);
        $verifier = $this->mock(VerifyBackupArchive::class);
        $verifier->shouldReceive('handle')->once()->with($path)->andReturn($verification);
        $this->createOperation($path, hash('sha256', 'approved'));

        try {
            $this->runPhase(new VerifyRestoreArchive(self::OPERATION));
            $this->fail('A changed archive must stop the chain.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The selected backup changed or failed verification.', $exception->getMessage());
        }

        $this->assertSame('failed', $verification->fresh()->status);
        $this->assertSame([], $this->operation()['checkpoints']);
    }

    public function test_a_phase_refuses_to_run_without_the_restore_lease(): void
    {
        $this->createOperation($this->folder().'/target.zip', 'checksum');
        app(RestoreOperationStore::class)->releaseLease(self::OPERATION);

        $this->expectExceptionMessage('Another restore is already running.');

        $this->runPhase(new VerifyRestoreArchive(self::OPERATION));
    }

    public function test_a_failed_phase_records_its_step_keeps_maintenance_required_and_releases_the_lease(): void
    {
        $this->createOperation($this->folder().'/target.zip', 'checksum', ['maintenance_on' => true], ['maintenance_required' => true]);
        Log::spy();

        (new RestoreBackupDatabase(self::OPERATION))->failed(new RuntimeException('Job timed out'));

        $operation = $this->operation();
        $this->assertSame('failed', $operation['status']);
        $this->assertSame('database', $operation['failed_step']);
        $this->assertSame('Job timed out', $operation['error']);
        $this->assertTrue($operation['maintenance_required']);
        $this->assertArrayHasKey('finished_at', $operation);
        $this->assertFalse(app(RestoreOperationStore::class)->holdsLease(self::OPERATION));
        $this->assertTrue(app(RestoreOperationStore::class)->isResumable($operation));
        Log::shouldHaveReceived('critical')->once();
    }

    public function test_a_phase_killed_before_maintenance_does_not_require_maintenance(): void
    {
        $this->createOperation($this->folder().'/target.zip', 'checksum');

        (new VerifyRestoreArchive(self::OPERATION))->failed(null);

        $operation = $this->operation();
        $this->assertSame('failed', $operation['status']);
        $this->assertSame('verify', $operation['failed_step']);
        $this->assertSame('The restore job stopped unexpectedly.', $operation['error']);
        $this->assertFalse($operation['maintenance_required']);
        $this->assertFalse(app(RestoreOperationStore::class)->isResumable($operation));
    }

    public function test_a_late_failure_does_not_replace_a_completed_restore(): void
    {
        $this->createOperation($this->folder().'/target.zip', 'checksum', status: 'completed');

        (new FinishBackupRestore(self::OPERATION))->failed(new RuntimeException('late'));

        $this->assertSame('completed', $this->operation()['status']);
    }

    public function test_a_safety_backup_that_fails_verification_stops_before_maintenance(): void
    {
        Storage::fake('backups');
        $safetyPath = $this->folder().'/safety.zip';
        $verifier = $this->mock(VerifyBackupArchive::class);
        $verifier->shouldReceive('handle')->once()->with($safetyPath)->andReturn(BackupVerification::factory()->make(['status' => 'failed', 'checksum' => null]));
        Artisan::shouldReceive('call')->once()->with('backup:run', \Mockery::any())->andReturnUsing(function () use ($safetyPath): int {
            Storage::disk('backups')->put($safetyPath, 'safety');

            return 0;
        });
        $this->createOperation($this->folder().'/target.zip', 'checksum', ['verified' => true]);

        $this->expectExceptionMessage('The pre-restore safety backup failed verification.');

        $this->runPhase(new CreateRestoreSafetyBackup(self::OPERATION));
    }

    private function fakeMaintenanceMode(bool $active): void
    {
        $this->app->instance(MaintenanceMode::class, new class($active) implements MaintenanceMode
        {
            public function __construct(private bool $isActive) {}

            public function activate(array $payload): void {}

            public function deactivate(): void {}

            public function active(): bool
            {
                return $this->isActive;
            }

            public function data(): array
            {
                return [];
            }
        });
    }

    /** @return list<RestoreBackupPhase> */
    private function chain(): array
    {
        return [
            new VerifyRestoreArchive(self::OPERATION),
            new CreateRestoreSafetyBackup(self::OPERATION),
            new EnterRestoreMaintenance(self::OPERATION),
            new RestoreBackupDatabase(self::OPERATION),
            new RestoreBackupFiles(self::OPERATION),
            new FinishBackupRestore(self::OPERATION),
        ];
    }

    private function runPhase(RestoreBackupPhase $phase): void
    {
        app()->call([$phase, 'handle']);
    }

    /**
     * @param  array<string,string>  $checksums  archive path => checksum reported as verified
     */
    private function mockVerifier(array $checksums): VerifyBackupArchive
    {
        $verifier = $this->mock(VerifyBackupArchive::class);
        foreach ($checksums as $path => $checksum) {
            $verifier->shouldReceive('handle')->once()->with($path)->andReturn(BackupVerification::factory()->make(['path' => $path, 'status' => 'verified', 'checksum' => $checksum]));
        }

        return $verifier;
    }

    /**
     * @param  array<string,mixed>  $checkpoints
     * @param  array<string,mixed>  $attributes
     */
    private function createOperation(string $path, string $checksum, array $checkpoints = [], array $attributes = [], string $status = 'queued'): void
    {
        $operations = app(RestoreOperationStore::class);
        $operations->create(self::OPERATION, [
            'path' => $path,
            'checksum' => $checksum,
            'status' => $status,
            'requested_by' => 'Admin',
            'requested_at' => now()->toIso8601String(),
            'checkpoints' => $checkpoints,
            ...$attributes,
        ]);
        $this->assertTrue($operations->claimLease(self::OPERATION));
    }

    /** @return array<string,mixed> */
    private function operation(): array
    {
        return app(RestoreOperationStore::class)->find(self::OPERATION) ?? [];
    }

    private function folder(): string
    {
        return (string) config('backup.backup.name');
    }

    /**
     * @param  array<string,string>  $entries
     * @return array{string,string}
     */
    private function createArchive(array $entries): array
    {
        $path = $this->folder().'/target.zip';
        $absolutePath = Storage::disk('backups')->path($path);
        File::ensureDirectoryExists(dirname($absolutePath));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($absolutePath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($entries as $entry => $contents) {
            $zip->addFromString($entry, $contents);
        }
        $zip->close();

        return [$path, (string) hash_file('sha256', $absolutePath)];
    }
}
