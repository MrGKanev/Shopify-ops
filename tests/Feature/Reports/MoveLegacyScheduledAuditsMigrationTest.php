<?php

namespace Tests\Feature\Reports;

use App\Application\Reports\DispatchScheduledReport;
use App\Application\Reports\RunAudit;
use App\Jobs\RunQueuedReport;
use App\Models\ReportSchedule;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MoveLegacyScheduledAuditsMigrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_enabled_daily_audits_become_run_audit_schedules_owned_by_a_store_administrator(): void
    {
        $this->travelTo(Carbon::parse('2026-12-22 10:00:00', 'UTC'));
        $migration = $this->migration();
        $migration->down();
        [$beforeTime, $afterTime, $withoutAdmin, $disabled, $alreadyScheduled] = Store::factory()->count(5)->create();
        $operator = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $beforeTime->users()->attach([$operator->id, $admin->id]);
        $afterTime->users()->attach($admin->id);
        $withoutAdmin->users()->attach($operator->id);
        ReportSchedule::factory()->for($alreadyScheduled)->create(['tool' => 'run_audit']);
        foreach ([[$beforeTime, true, '08:30:00'], [$afterTime, true, '23:15:00'], [$withoutAdmin, true, '07:00:00'], [$disabled, false, '07:00:00'], [$alreadyScheduled, true, '07:00:00']] as [$store, $enabled, $time]) {
            DB::table('stores')->where('id', $store->id)->update(['scheduled_audit_enabled' => $enabled, 'scheduled_audit_time' => $time]);
        }

        $migration->up();

        $this->assertFalse(Schema::hasColumn('stores', 'scheduled_audit_enabled'));
        $this->assertFalse(Schema::hasTable('audit_jobs'));
        $this->assertFalse($disabled->reportSchedules()->exists());
        $this->assertSame(1, $alreadyScheduled->reportSchedules()->count());

        $schedule = $beforeTime->reportSchedules()->sole();
        $this->assertSame(
            ['run_audit', $admin->id, true, true, 'daily', '08:30', 'UTC', 31, 0, [], []],
            [$schedule->tool, $schedule->user_id, $schedule->enabled, $schedule->uses_date_range, $schedule->frequency, $schedule->time, $schedule->timezone, $schedule->lookback_days, $schedule->end_offset_days, $schedule->arguments, $schedule->parameters],
        );
        $this->assertSame('2026-12-23 08:30:00', $schedule->next_run_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-22 23:15:00', $afterTime->reportSchedules()->sole()->next_run_at?->format('Y-m-d H:i:s'));

        $orphan = $withoutAdmin->reportSchedules()->sole();
        $this->assertSame([null, false, null], [$orphan->user_id, $orphan->enabled, $orphan->next_run_at]);
    }

    public function test_migrated_schedule_dispatches_an_audit_with_the_original_date_range(): void
    {
        $this->travelTo(Carbon::parse('2026-12-22 07:00:00', 'UTC'));
        $migration = $this->migration();
        $migration->down();
        $store = Store::factory()->create();
        $admin = User::factory()->admin()->create();
        $store->users()->attach($admin);
        DB::table('stores')->where('id', $store->id)->update(['scheduled_audit_enabled' => true, 'scheduled_audit_time' => '08:30:00']);
        $migration->up();
        Queue::fake([RunQueuedReport::class]);
        $this->travelTo(Carbon::parse('2026-12-22 08:30:00', 'UTC'));

        $run = app(DispatchScheduledReport::class)->handle($store->reportSchedules()->sole());

        $this->assertNotNull($run);
        $this->assertSame(RunAudit::class, $run->report);
        $this->assertSame(['2026-11-22', '2026-12-22'], $run->arguments);
        $this->assertSame($admin->id, $run->user_id);
        Queue::assertPushed(RunQueuedReport::class, fn (RunQueuedReport $job): bool => $job->reportRunId === $run->id);
    }

    private function migration(): Migration
    {
        return require glob(database_path('migrations/*move_legacy_scheduled_audits_to_report_schedules.php'))[0];
    }
}
