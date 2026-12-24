<?php

namespace Tests\Feature\Console\Commands;

use App\Application\Operations\DetectOperationalAnomalies as AnomalyDetector;
use App\Application\Reports\RunAudit;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Enums\ReportRunStatus;
use App\Models\OperationalIssue;
use App\Models\ReportRun;
use App\Models\ReportSchedule;
use App\Models\Store;
use App\Models\WebhookEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\TestCase;

class DetectOperationalAnomaliesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_it_creates_an_issue_for_a_webhook_failure_spike(): void
    {
        $this->travelTo(Carbon::parse('2026-09-15 12:00:00'));
        $store = Store::factory()->create();
        WebhookEvent::factory()->count(3)->for($store)->create([
            'status' => 'failed',
            'occurred_at' => now()->subMinutes(20),
        ]);

        $this->artisan('operations:detect-anomalies')
            ->expectsOutput('Detected 1 operational anomaly signal(s).')
            ->assertSuccessful();

        $issue = $store->operationalIssues()->where('reference', 'webhook_failures')->sole();
        $this->assertSame(IssuePriority::High, $issue->priority);
        $this->assertSame(3, $issue->payload['current']);
        $this->assertSame(0, $issue->payload['baseline_average']);
    }

    public function test_a_failing_store_is_reported_and_the_other_stores_are_still_scanned(): void
    {
        $failing = Store::factory()->create();
        $healthy = Store::factory()->create();
        $detector = $this->mock(AnomalyDetector::class);
        $detector->shouldReceive('handle')->once()->withArgs(fn (Store $store): bool => $store->is($failing))->andThrow(new RuntimeException('Shopify unavailable'));
        $detector->shouldReceive('handle')->once()->withArgs(fn (Store $store): bool => $store->is($healthy))->andReturn(2);
        Exceptions::fake();

        $this->artisan('operations:detect-anomalies')
            ->expectsOutput('Detected 2 operational anomaly signal(s). 1 store scan(s) failed.')
            ->assertFailed();

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Shopify unavailable');
    }

    public function test_it_uses_the_historical_baseline_and_keeps_stores_isolated(): void
    {
        $this->travelTo(Carbon::parse('2026-09-15 12:00:00'));
        $store = Store::factory()->create();
        $otherStore = Store::factory()->create();
        WebhookEvent::factory()->count(3)->for($store)->create(['status' => 'failed', 'occurred_at' => now()->subMinutes(10)]);
        WebhookEvent::factory()->count(48)->for($store)->create(['status' => 'failed', 'occurred_at' => now()->subHours(2)]);
        WebhookEvent::factory()->count(3)->for($otherStore)->create(['status' => 'failed', 'occurred_at' => now()->subMinutes(10)]);

        $this->artisan('operations:detect-anomalies')->assertSuccessful();

        $this->assertFalse($store->operationalIssues()->where('source_tool', 'anomaly_detection')->exists());
        $this->assertTrue($otherStore->operationalIssues()->where('reference', 'webhook_failures')->exists());
    }

    public function test_it_detects_audit_and_issue_spikes_and_resolves_recovered_signals(): void
    {
        $this->travelTo(Carbon::parse('2026-09-15 12:00:00'));
        $store = Store::factory()->create();
        foreach (range(1, 2) as $index) {
            $store->runLogs()->create(['tool' => "audit_{$index}", 'status' => 'error', 'error' => '', 'created_at' => now()->subHours($index)]);
        }
        OperationalIssue::factory()->count(5)->for($store)->create(['created_at' => now()->subHours(3)]);

        $this->artisan('operations:detect-anomalies')->assertSuccessful();

        $this->assertSame(2, $store->operationalIssues()->where('source_tool', 'anomaly_detection')->where('status', 'open')->count());

        $this->travel(2)->days();
        $this->artisan('operations:detect-anomalies')->assertSuccessful();

        $this->assertSame(2, $store->operationalIssues()->where('source_tool', 'anomaly_detection')->where('status', 'resolved')->count());
    }

    public function test_the_anomaly_scan_is_scheduled_hourly_without_overlap(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($scheduledEvent): bool => str_contains((string) $scheduledEvent->command, 'operations:detect-anomalies'));

        $this->assertNotNull($event);
        $this->assertSame('10 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(120, $event->expiresAt);
    }

    public function test_it_flags_a_scheduled_audit_that_was_not_dispatched_and_resolves_it_after_success(): void
    {
        $this->travelTo(Carbon::parse('2026-09-15 11:05:00'));
        $schedule = $this->auditSchedule(Carbon::parse('2026-09-15 09:00:00'));
        $store = $schedule->store;
        $this->artisan('operations:detect-anomalies')->assertSuccessful();

        $issue = $store->operationalIssues()->where('reference', 'scheduled_audit_stale')->sole();
        $this->assertSame(IssueStatus::Open, $issue->status);
        $this->assertSame('Scheduled audit has not completed', $issue->title);

        $this->travelTo(Carbon::parse('2026-09-15 11:20:00'));
        $this->scheduledRun($schedule, ReportRunStatus::Completed, Carbon::parse('2026-09-15 09:00:00'));
        $schedule->update(['next_run_at' => Carbon::parse('2026-09-16 09:00:00')]);
        $this->artisan('operations:detect-anomalies')->assertSuccessful();

        $this->assertSame(IssueStatus::Resolved, $issue->fresh()->status);
    }

    public function test_it_waits_for_a_recent_scheduled_audit_and_flags_it_once_it_stalls(): void
    {
        $this->travelTo(Carbon::parse('2026-09-15 00:35:00'));
        $schedule = $this->auditSchedule(Carbon::parse('2026-09-16 00:30:00'));
        $store = $schedule->store;
        $this->scheduledRun($schedule, ReportRunStatus::Running, Carbon::parse('2026-09-15 00:30:00'));

        $this->artisan('operations:detect-anomalies')->assertSuccessful();
        $this->assertFalse($store->operationalIssues()->where('reference', 'scheduled_audit_stale')->exists());

        $this->travelTo(Carbon::parse('2026-09-15 01:35:00'));
        $this->artisan('operations:detect-anomalies')->assertSuccessful();
        $this->assertTrue($store->operationalIssues()->where('reference', 'scheduled_audit_stale')->exists());
    }

    public function test_a_failed_scheduled_audit_is_flagged_and_a_paused_schedule_is_not(): void
    {
        $this->travelTo(Carbon::parse('2026-09-15 12:00:00'));
        $schedule = $this->auditSchedule(Carbon::parse('2026-09-16 09:00:00'));
        $this->scheduledRun($schedule, ReportRunStatus::Failed, Carbon::parse('2026-09-15 09:00:00'));
        $paused = $this->auditSchedule(Carbon::parse('2026-09-14 09:00:00'), enabled: false);

        $this->artisan('operations:detect-anomalies')->assertSuccessful();

        $this->assertTrue($schedule->store->operationalIssues()->where('reference', 'scheduled_audit_stale')->exists());
        $this->assertFalse($paused->store->operationalIssues()->where('reference', 'scheduled_audit_stale')->exists());
    }

    private function auditSchedule(Carbon $nextRunAt, bool $enabled = true): ReportSchedule
    {
        return ReportSchedule::factory()->create(['tool' => 'run_audit', 'name' => 'Run Audit', 'uses_date_range' => true, 'enabled' => $enabled, 'next_run_at' => $nextRunAt]);
    }

    private function scheduledRun(ReportSchedule $schedule, ReportRunStatus $status, Carbon $scheduledFor): ReportRun
    {
        $run = $schedule->store->reportRuns()->create([
            'tool' => 'run_audit', 'report' => RunAudit::class, 'arguments' => [], 'arguments_hash' => hash('sha256', (string) $scheduledFor),
            'status' => $status, 'started_at' => $scheduledFor, 'finished_at' => $status->isPending() ? null : now(),
        ]);
        $run->forceFill(['report_schedule_id' => $schedule->id, 'scheduled_for' => $scheduledFor])->save();

        return $run;
    }
}
