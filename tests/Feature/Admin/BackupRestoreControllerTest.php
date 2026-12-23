<?php

namespace Tests\Feature\Admin;

use App\Application\Backups\DispatchRestoreChain;
use App\Application\Backups\RestoreOperationStore;
use App\Jobs\CreateRestoreSafetyBackup;
use App\Jobs\EnterRestoreMaintenance;
use App\Jobs\FinishBackupRestore;
use App\Jobs\RestoreBackupDatabase;
use App\Jobs\RestoreBackupFiles;
use App\Jobs\VerifyRestoreArchive;
use App\Models\BackupVerification;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class BackupRestoreControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/backup-operations'));

        parent::tearDown();
    }

    public function test_only_an_administrator_can_start_a_restore(): void
    {
        Storage::fake('backups');
        $path = $this->backupPath();
        Storage::disk('backups')->put($path, 'archive');
        BackupVerification::factory()->create(['path' => $path]);
        [$operator] = $this->makeUserAndStore(false);

        $this->actingAs($operator)->post(route('admin.backups.restore'), [
            'path' => $path,
            'confirmation' => basename($path),
        ])->assertForbidden();

        $operationDirectory = storage_path('app/backup-operations');
        $this->assertSame([], File::isDirectory($operationDirectory) ? File::files($operationDirectory) : []);
    }

    public function test_restore_requires_a_verified_archive_and_exact_name_confirmation(): void
    {
        Storage::fake('backups');
        $path = $this->backupPath();
        Storage::disk('backups')->put($path, 'archive');
        [$admin] = $this->makeUserAndStore(true);

        $this->actingAs($admin)->post(route('admin.backups.restore'), [
            'path' => $path,
            'confirmation' => basename($path),
        ])->assertSessionHasErrors('restore');

        BackupVerification::factory()->create(['path' => $path]);
        $this->actingAs($admin)->post(route('admin.backups.restore'), [
            'path' => $path,
            'confirmation' => 'wrong.zip',
        ])->assertSessionHasErrors('confirmation');
    }

    public function test_admin_can_queue_the_restore_chain_of_a_verified_archive_on_the_restore_queue(): void
    {
        Storage::fake('backups');
        $path = $this->backupPath();
        Storage::disk('backups')->put($path, 'archive');
        $verification = BackupVerification::factory()->create(['path' => $path]);
        [$admin] = $this->makeUserAndStore(true);
        Queue::fake();

        $this->actingAs($admin)->post(route('admin.backups.restore'), [
            'path' => $path,
            'confirmation' => basename($path),
        ])->assertSessionHas('status');

        Queue::assertPushedOn('restore', VerifyRestoreArchive::class, fn (VerifyRestoreArchive $job): bool => $job->connection === 'restore' && $job->tries === 1);
        Queue::assertPushedWithChain(VerifyRestoreArchive::class, [
            CreateRestoreSafetyBackup::class,
            EnterRestoreMaintenance::class,
            RestoreBackupDatabase::class,
            RestoreBackupFiles::class,
            FinishBackupRestore::class,
        ]);

        $operations = File::glob(storage_path('app/backup-operations/*.json'));
        $this->assertCount(1, $operations);
        $operation = json_decode(File::get($operations[0]), true);
        $this->assertSame('queued', $operation['status']);
        $this->assertSame($path, $operation['path']);
        $this->assertSame($verification->checksum, $operation['checksum']);
        $this->assertSame([], $operation['checkpoints']);
        $this->assertTrue(app(RestoreOperationStore::class)->holdsLease($operation['id']));
    }

    public function test_a_restore_that_cannot_be_queued_is_marked_failed_and_releases_the_lease(): void
    {
        Storage::fake('backups');
        $path = $this->backupPath();
        Storage::disk('backups')->put($path, 'archive');
        BackupVerification::factory()->create(['path' => $path]);
        [$admin] = $this->makeUserAndStore(true);
        $this->mock(DispatchRestoreChain::class)->shouldReceive('handle')->once()->andThrow(new RuntimeException('Connection refused'));

        $this->actingAs($admin)->post(route('admin.backups.restore'), [
            'path' => $path,
            'confirmation' => basename($path),
        ])->assertSessionHasErrors('restore');

        $operations = File::glob(storage_path('app/backup-operations/*.json'));
        $this->assertCount(1, $operations);
        $operation = json_decode(File::get($operations[0]), true);
        $this->assertSame('failed', $operation['status']);
        $this->assertStringContainsString('Connection refused', $operation['error']);
        $this->assertFalse(app(RestoreOperationStore::class)->holdsLease($operation['id']));
        $this->assertTrue(app(RestoreOperationStore::class)->claimLease((string) Str::uuid()));
    }

    public function test_a_resume_that_cannot_be_queued_stays_resumable_and_releases_the_lease(): void
    {
        Storage::fake('backups');
        Storage::disk('backups')->put($this->backupPath(), 'archive');
        [$admin] = $this->makeUserAndStore(true);
        $operationId = $this->createOperation(lease: false);
        $this->mock(DispatchRestoreChain::class)->shouldReceive('handle')->once()->andThrow(new RuntimeException('Connection refused'));

        $this->actingAs($admin)->post(route('admin.backups.restore.resume'), [
            'operation' => $operationId,
            'confirmation' => basename($this->backupPath()),
        ])->assertSessionHasErrors('restore');

        $operations = app(RestoreOperationStore::class);
        $operation = $operations->find($operationId);
        $this->assertSame('failed', $operation['status']);
        $this->assertTrue($operations->isResumable($operation));
        $this->assertFalse($operations->holdsLease($operationId));
    }

    public function test_a_restore_is_refused_while_another_restore_is_active(): void
    {
        Storage::fake('backups');
        $path = $this->backupPath();
        Storage::disk('backups')->put($path, 'archive');
        BackupVerification::factory()->create(['path' => $path]);
        [$admin] = $this->makeUserAndStore(true);
        $this->createOperation(['status' => 'running']);
        Queue::fake();

        $this->actingAs($admin)->post(route('admin.backups.restore'), [
            'path' => $path,
            'confirmation' => basename($path),
        ])->assertSessionHasErrors('restore');

        Queue::assertNothingPushed();
    }

    public function test_only_an_administrator_can_resume_a_restore(): void
    {
        [$operator] = $this->makeUserAndStore(false);
        $operationId = $this->createOperation(lease: false);
        Queue::fake();

        $this->actingAs($operator)->post(route('admin.backups.restore.resume'), [
            'operation' => $operationId,
            'confirmation' => basename($this->backupPath()),
        ])->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_resume_requires_the_exact_archive_name_and_an_existing_operation(): void
    {
        [$admin] = $this->makeUserAndStore(true);
        $operationId = $this->createOperation(lease: false);
        Queue::fake();

        $this->actingAs($admin)->post(route('admin.backups.restore.resume'), [
            'operation' => $operationId,
            'confirmation' => 'wrong.zip',
        ])->assertSessionHasErrors('confirmation');
        $this->actingAs($admin)->post(route('admin.backups.restore.resume'), ['operation' => 'not-a-uuid', 'confirmation' => 'x'])
            ->assertSessionHasErrors('operation');
        $this->actingAs($admin)->post(route('admin.backups.restore.resume'), ['operation' => (string) Str::uuid(), 'confirmation' => 'x'])
            ->assertNotFound();

        Queue::assertNothingPushed();
    }

    public function test_admin_can_resume_a_failed_restore_from_its_checkpoints(): void
    {
        Storage::fake('backups');
        Storage::disk('backups')->put($this->backupPath(), 'archive');
        [$admin] = $this->makeUserAndStore(true);
        $operationId = $this->createOperation(lease: false);
        Queue::fake();

        $this->actingAs($admin)->post(route('admin.backups.restore.resume'), [
            'operation' => $operationId,
            'confirmation' => basename($this->backupPath()),
        ])->assertSessionHasNoErrors()->assertSessionHas('status');

        Queue::assertPushedOn('restore', VerifyRestoreArchive::class, fn (VerifyRestoreArchive $job): bool => $job->operationId === $operationId);
        $operation = app(RestoreOperationStore::class)->find($operationId);
        $this->assertSame('queued', $operation['status']);
        $this->assertNull($operation['error']);
        $this->assertNull($operation['failed_step']);
        $this->assertSame(1, $operation['resume_count']);
        $this->assertArrayHasKey('safety_backup', $operation['checkpoints']);
        $this->assertTrue(app(RestoreOperationStore::class)->holdsLease($operationId));
    }

    public function test_resume_is_refused_for_a_completed_restore(): void
    {
        Storage::fake('backups');
        Storage::disk('backups')->put($this->backupPath(), 'archive');
        [$admin] = $this->makeUserAndStore(true);
        $operationId = $this->createOperation(['status' => 'completed'], lease: false);
        Queue::fake();

        $this->actingAs($admin)->post(route('admin.backups.restore.resume'), [
            'operation' => $operationId,
            'confirmation' => basename($this->backupPath()),
        ])->assertSessionHasErrors('restore');

        Queue::assertNothingPushed();
    }

    public function test_resume_is_refused_when_the_archive_is_missing_or_different(): void
    {
        Storage::fake('backups');
        [$admin] = $this->makeUserAndStore(true);
        $operationId = $this->createOperation(lease: false);
        Queue::fake();
        $resume = fn () => $this->actingAs($admin)->post(route('admin.backups.restore.resume'), [
            'operation' => $operationId,
            'confirmation' => basename($this->backupPath()),
        ]);

        $resume()->assertSessionHasErrors('restore');
        Storage::disk('backups')->put($this->backupPath(), 're-uploaded but different');
        $resume()->assertSessionHasErrors('restore');

        Queue::assertNothingPushed();
        $this->assertSame('failed', app(RestoreOperationStore::class)->find($operationId)['status']);
    }

    public function test_resume_is_refused_while_another_restore_is_active(): void
    {
        Storage::fake('backups');
        Storage::disk('backups')->put($this->backupPath(), 'archive');
        [$admin] = $this->makeUserAndStore(true);
        $operationId = $this->createOperation(lease: false);
        $this->createOperation(['status' => 'running']);
        Queue::fake();

        $this->actingAs($admin)->post(route('admin.backups.restore.resume'), [
            'operation' => $operationId,
            'confirmation' => basename($this->backupPath()),
        ])->assertSessionHasErrors('restore');

        Queue::assertNothingPushed();
    }

    public function test_a_stalled_restore_no_longer_blocks_and_can_be_resumed(): void
    {
        Storage::fake('backups');
        Storage::disk('backups')->put($this->backupPath(), 'archive');
        [$admin] = $this->makeUserAndStore(true);
        $operationId = $this->createOperation(['status' => 'running']);
        $this->travel(3)->hours();
        $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
        Queue::fake();

        $this->actingAs($admin)->post(route('admin.backups.restore.resume'), [
            'operation' => $operationId,
            'confirmation' => basename($this->backupPath()),
        ])->assertSessionHasNoErrors();

        Queue::assertPushed(VerifyRestoreArchive::class);
    }

    public function test_backups_page_shows_the_failed_step_file_progress_and_the_resume_action(): void
    {
        Storage::fake('backups');
        [$admin] = $this->makeUserAndStore(true);
        $this->createOperation(['failed_step' => 'files', 'error' => 'Job timed out', 'maintenance_required' => true], [
            'files_restored' => ['restored' => 120, 'total' => 300],
        ], lease: false);
        $this->createOperation(['status' => 'completed']);

        $this->actingAs($admin)->get(route('admin.backups.index'))
            ->assertOk()
            ->assertSeeText('Спря на стъпка „възстановяване на файловете“: Job timed out')
            ->assertSeeText('Файлове: 120/300')
            ->assertSeeText('Продължи restore')
            ->assertSee(route('admin.backups.restore.resume'), false);
    }

    /**
     * Creates a failed operation with recorded checkpoints for the archive at backupPath().
     *
     * @param  array<string,mixed>  $attributes
     * @param  array<string,mixed>|null  $checkpoints
     */
    private function createOperation(array $attributes = [], ?array $checkpoints = null, bool $lease = true): string
    {
        $operationId = (string) Str::uuid();
        $operations = app(RestoreOperationStore::class);
        $operations->create($operationId, [
            'path' => $this->backupPath(),
            'checksum' => hash('sha256', 'archive'),
            'status' => 'failed',
            'requested_by' => 'Admin',
            'requested_at' => now()->toIso8601String(),
            'error' => 'Restore write failed',
            'checkpoints' => $checkpoints ?? [
                'verified' => now()->toIso8601String(),
                'safety_backup' => ['path' => 'safety.zip', 'checksum' => hash('sha256', 'safety')],
            ],
            ...$attributes,
        ]);
        if ($lease) {
            $this->assertTrue($operations->claimLease($operationId));
        }

        return $operationId;
    }

    private function backupPath(): string
    {
        return (string) config('backup.backup.name').'/old-backup.zip';
    }

    /** @return array{User, Store} */
    private function makeUserAndStore(bool $administrator): array
    {
        $user = $administrator ? User::factory()->admin()->create() : User::factory()->operator()->create();
        $store = Store::factory()->create();
        $user->stores()->attach($store);

        return [$user, $store];
    }

    public function test_restore_requires_a_recent_password_confirmation(): void
    {
        $this->flushSession();
        Storage::fake('backups');
        $path = $this->backupPath();
        Storage::disk('backups')->put($path, 'archive');
        BackupVerification::factory()->create(['path' => $path]);
        [$admin] = $this->makeUserAndStore(true);
        Queue::fake();

        $this->actingAs($admin)->from(route('admin.backups.index'))->post(route('admin.backups.restore'), [
            'path' => $path,
            'confirmation' => basename($path),
        ])->assertRedirect(route('password.confirm'));

        $this->assertSame(route('admin.backups.index'), session('url.intended'));
        Queue::assertNotPushed(RestoreBackup::class);
    }
}
