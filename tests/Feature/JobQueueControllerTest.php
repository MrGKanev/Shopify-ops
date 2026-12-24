<?php

namespace Tests\Feature;

use App\Application\Reports\RunAudit;
use App\Enums\ReportRunStatus;
use App\Models\ReportRun;
use App\Models\RunLog;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class JobQueueControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_access_and_safe_pending_failed_job_visibility(): void
    {
        $this->get('/jobs')->assertRedirect(route('login'));
        [$viewer] = $this->userWithStore();
        $this->actingAs($viewer)->get('/jobs')->assertForbidden();
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => json_encode(['displayName' => '<script>Pending</script>']), 'attempts' => 1, 'available_at' => time(), 'created_at' => time()]);
        DB::table('failed_jobs')->insert(['uuid' => 'job-1', 'connection' => 'database', 'queue' => 'default', 'payload' => json_encode(['displayName' => '<img>Failed</img>']), 'exception' => 'secret-token']);
        $admin = User::factory()->admin()->create();
        $admin->stores()->attach(Store::factory()->create());
        $this->actingAs($admin)->get('/jobs')->assertOk()->assertSeeText('Pending · 1')->assertSeeText('Failed · 1')->assertDontSee('<script>', false)->assertDontSee('<img>', false)->assertDontSeeText('secret-token');
    }

    public function test_admin_sees_a_horizon_link_instead_of_the_pending_table_when_queue_is_redis(): void
    {
        config(['queue.default' => 'redis']);
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $admin->stores()->attach($store);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => json_encode(['displayName' => 'Ignored']), 'attempts' => 1, 'available_at' => time(), 'created_at' => time()]);

        $this->actingAs($admin)->get('/jobs')
            ->assertOk()
            ->assertDontSeeText('Pending · 1')
            ->assertSee(url(config('horizon.path')));
    }

    public function test_non_admin_cannot_see_global_queue_details_when_queue_is_redis(): void
    {
        config(['queue.default' => 'redis']);
        [$operator] = $this->userWithStore(true);

        $this->actingAs($operator)->get('/jobs')
            ->assertOk()
            ->assertDontSeeText('Pending · 0')
            ->assertDontSee(url(config('horizon.path')))
            ->assertDontSeeText('Failed jobs');
    }

    public function test_retry_and_forget_only_existing_failed_jobs(): void
    {
        $admin = User::factory()->admin()->create();
        $admin->stores()->attach(Store::factory()->create());
        DB::table('failed_jobs')->insert(['uuid' => 'job-1', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x']);
        Artisan::shouldReceive('call')->once()->with('queue:retry', ['id' => ['job-1']])->andReturn(0);
        $this->actingAs($admin)->post('/jobs/failed/job-1/retry')->assertRedirect();
        Artisan::shouldReceive('call')->once()->with('queue:forget', ['id' => 'job-1'])->andReturn(0);
        $this->actingAs($admin)->delete('/jobs/failed/job-1')->assertRedirect();
        $this->actingAs($admin)->post('/jobs/failed/missing/retry')->assertNotFound();
    }

    public function test_page_shows_only_the_active_stores_audit_execution_statuses(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $otherStore = Store::factory()->create();
        $this->auditRun($store, ReportRunStatus::Completed, '2026-09-01', '2026-09-12');
        $this->auditRun($otherStore, ReportRunStatus::Failed, '2026-08-01', '2026-08-31');

        $this->actingAs($operator)->get('/jobs')
            ->assertOk()
            ->assertSeeText('Audit executions')
            ->assertSeeText('2026-09-01 → 2026-09-12')
            ->assertDontSeeText('2026-08-01 → 2026-08-31');
    }

    public function test_operator_cannot_see_global_jobs_or_retry_or_remove_a_foreign_failure(): void
    {
        [$operator] = $this->userWithStore(true);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => json_encode(['displayName' => 'ForeignPendingJob']), 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);
        DB::table('failed_jobs')->insert(['uuid' => 'foreign-job', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'private-error']);
        Artisan::shouldReceive('call')->never();

        $this->actingAs($operator)->get('/jobs')->assertOk()
            ->assertDontSeeText('ForeignPendingJob')->assertDontSeeText('foreign-job')
            ->assertDontSeeText('Failed jobs')->assertDontSeeText('Pending · 1');
        $this->post('/jobs/failed/foreign-job/retry')->assertForbidden();
        $this->delete('/jobs/failed/foreign-job')->assertForbidden();
        $this->assertDatabaseHas('failed_jobs', ['uuid' => 'foreign-job']);
    }

    public function test_completed_audit_execution_shows_rows_found_and_failed_shows_its_reason(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $store->runLogs()->create(['tool' => 'run_audit', 'status' => 'ok', 'start_date' => '2026-09-01', 'end_date' => '2026-09-12', 'rows_found' => 4]);
        $this->auditRun($store, ReportRunStatus::Completed, '2026-09-01', '2026-09-12');
        $this->auditRun($store, ReportRunStatus::Failed, '2026-08-01', '2026-08-31')->forceFill(['failure_reason' => 'ShipStation is unavailable.'])->save();

        $this->actingAs($operator)->get('/jobs')
            ->assertOk()
            ->assertSeeText('4 missing')
            ->assertSeeText('ShipStation is unavailable.')
            ->assertSeeTextInOrder(['2026-09-01 → 2026-09-12', 'Completed', '4 missing'])
            ->assertSeeTextInOrder(['2026-08-01 → 2026-08-31', 'Failed', 'ShipStation is unavailable.']);
    }

    public function test_audit_rows_found_only_loads_run_logs_within_the_displayed_ranges(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $store->runLogs()->create(['tool' => 'run_audit', 'status' => 'ok', 'start_date' => '2026-09-01', 'end_date' => '2026-09-12', 'rows_found' => 4]);
        $store->runLogs()->create(['tool' => 'run_audit', 'status' => 'issues_found', 'start_date' => '2026-09-01', 'end_date' => '2026-09-12', 'rows_found' => 7]);
        $store->runLogs()->create(['tool' => 'run_audit', 'status' => 'ok', 'start_date' => '2025-01-01', 'end_date' => '2025-01-31', 'rows_found' => 99]);
        $store->runLogs()->create(['tool' => 'run_audit', 'status' => 'error', 'start_date' => null, 'end_date' => null, 'rows_found' => 98]);
        $store->runLogs()->create(['tool' => 'shopify_backlog', 'status' => 'ok', 'start_date' => '2026-09-01', 'end_date' => '2026-09-12', 'rows_found' => 97]);
        $this->auditRun($store, ReportRunStatus::Completed, '2026-09-01', '2026-09-12');
        $loadedRowsFound = [];
        RunLog::retrieved(function (RunLog $run) use (&$loadedRowsFound): void {
            $loadedRowsFound[] = $run->rows_found;
        });

        $this->actingAs($operator)->get('/jobs')
            ->assertOk()
            ->assertSeeText('7 missing')
            ->assertDontSeeText('4 missing');

        $this->assertSame([4, 7], $loadedRowsFound);
    }

    private function auditRun(Store $store, ReportRunStatus $status, string $startDate, string $endDate): ReportRun
    {
        return $store->reportRuns()->create([
            'tool' => 'run_audit', 'report' => RunAudit::class, 'arguments' => [$startDate, $endDate], 'arguments_hash' => hash('sha256', $startDate.$endDate),
            'start_date' => $startDate, 'end_date' => $endDate, 'status' => $status, 'finished_at' => $status->isPending() ? null : now(),
        ]);
    }
}
