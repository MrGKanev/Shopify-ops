<?php

namespace Tests\Feature\Application\Backups;

use App\Jobs\CreateRestoreSafetyBackup;
use App\Jobs\EnterRestoreMaintenance;
use App\Jobs\FinishBackupRestore;
use App\Jobs\RestoreBackupDatabase;
use App\Jobs\RestoreBackupFiles;
use App\Jobs\RestoreBackupPhase;
use App\Jobs\VerifyRestoreArchive;
use Laravel\Horizon\ProvisioningPlan;
use Tests\TestCase;

class RestoreQueueConfigurationTest extends TestCase
{
    public function test_every_environment_runs_a_single_forced_restore_worker_whose_timeouts_fit_inside_retry_after(): void
    {
        $retryAfter = (int) config('queue.connections.restore.retry_after');
        $this->assertSame('redis', config('queue.connections.restore.driver'));

        $restore = null;
        foreach (ProvisioningPlan::get('test-master')->toSupervisorOptions() as $environment => $supervisors) {
            $restoreSupervisors = $supervisors->filter(fn ($options): bool => in_array('restore', explode(',', $options->queue), true));

            $this->assertCount(1, $restoreSupervisors, "{$environment} must run exactly one restore supervisor.");
            $restore = $restoreSupervisors->first();
            $this->assertSame('restore', $restore->connection);
            $this->assertTrue($restore->force, 'The restore supervisor must keep working in maintenance mode.');
            $this->assertSame(1, $restore->maxProcesses);
            $this->assertSame(1, $restore->maxTries);
            $this->assertLessThan($retryAfter, $restore->timeout);
        }
        $this->assertNotNull($restore);

        foreach ([VerifyRestoreArchive::class, CreateRestoreSafetyBackup::class, EnterRestoreMaintenance::class, RestoreBackupDatabase::class, RestoreBackupFiles::class, FinishBackupRestore::class] as $phaseClass) {
            /** @var RestoreBackupPhase $phase */
            $phase = new $phaseClass('operation');
            $this->assertSame('restore', $phase->connection);
            $this->assertSame('restore', $phase->queue);
            $this->assertSame(1, $phase->tries);
            $this->assertLessThan($restore->timeout, $phase->timeout);
        }
    }

    public function test_application_jobs_wait_for_the_transaction_while_restore_phases_dispatch_at_once(): void
    {
        $this->assertTrue(config('queue.connections.redis.after_commit'));
        $this->assertFalse(config('queue.connections.restore.after_commit'));
    }
}
