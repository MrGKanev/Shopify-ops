<?php

namespace Tests\Feature\Application\Notifications;

use App\Application\Notifications\ReportDigestOutbox;
use App\Enums\ReportRunStatus;
use App\Models\ReportDigestDelivery;
use App\Models\ReportDigestExecution;
use App\Models\RunLog;
use App\Models\Store;
use App\Notifications\ReportDigestNotification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ReportDigestOutboxTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_report_stuck_running_past_the_retry_window_is_failed_and_the_other_sections_are_sent(): void
    {
        Notification::fake();
        [, $execution] = $this->pendingDigestWithRunningReport(startedMinutesAgo: 11);

        app(ReportDigestOutbox::class)->build($execution->id, $execution->revision, $execution->report_run_id);

        $this->assertSame(ReportRunStatus::Failed, $execution->reportRun->fresh()->status);
        $this->assertSame('prepared', $execution->fresh()->status);
        $this->assertSame([['tool' => 'run_audit', 'rows' => 4]], ReportDigestDelivery::query()->sole()->sections);
        Notification::assertSentOnDemandTimes(ReportDigestNotification::class, 1);
    }

    public function test_a_report_that_started_recently_is_waited_for_instead_of_being_failed(): void
    {
        Notification::fake();
        [, $execution] = $this->pendingDigestWithRunningReport(startedMinutesAgo: 2);

        app(ReportDigestOutbox::class)->build($execution->id, $execution->revision, $execution->report_run_id);

        $this->assertSame(ReportRunStatus::Running, $execution->reportRun->fresh()->status);
        $this->assertSame('pending', $execution->fresh()->status);
        $this->assertDatabaseCount('report_digest_deliveries', 0);
        Notification::assertNothingSent();
    }

    public function test_turning_the_operational_digest_off_after_queueing_closes_its_snapshot_and_sends_nothing(): void
    {
        Notification::fake();
        $store = Store::factory()->create(['email_rules' => ['operational_digest' => ['mode' => 'digest', 'threshold' => 0, 'include_zero' => true, 'email' => '']], 'default_alert_email' => 'ops@example.com']);
        $outbox = app(ReportDigestOutbox::class);
        $execution = $outbox->create($store, CarbonImmutable::today());
        $store->forceFill(['email_rules' => ['operational_digest' => ['mode' => 'off', 'threshold' => 0, 'include_zero' => true, 'email' => '']]])->save();

        $outbox->build($execution->id, $execution->revision, $execution->report_run_id);

        $this->assertSame(ReportRunStatus::Failed, $execution->reportRun->fresh()->status);
        $this->assertSame('empty', $execution->fresh()->status);
        Notification::assertNothingSent();
    }

    public function test_a_failed_build_with_nothing_else_to_send_releases_the_day_for_a_later_attempt(): void
    {
        $store = Store::factory()->create(['email_rules' => ['operational_digest' => ['mode' => 'digest', 'threshold' => 0, 'include_zero' => true, 'email' => '']], 'default_alert_email' => 'ops@example.com']);
        $outbox = app(ReportDigestOutbox::class);
        $execution = $outbox->create($store, CarbonImmutable::today());
        $execution->reportRun->forceFill(['status' => ReportRunStatus::Running, 'started_at' => now()])->save();

        $outbox->buildFailed($execution->id, $execution->revision, $execution->report_run_id);

        $this->assertSame(ReportRunStatus::Failed, $execution->reportRun->fresh()->status);
        $this->assertSame('empty', $execution->fresh()->status);
        $this->assertNull($store->fresh()->report_digest_sent_on);
        $this->assertNotNull($outbox->create($store, CarbonImmutable::today()));
    }

    /** @return array{Store, ReportDigestExecution} */
    private function pendingDigestWithRunningReport(int $startedMinutesAgo): array
    {
        $store = Store::factory()->create([
            'email_rules' => [
                'run_audit' => ['mode' => 'digest', 'threshold' => 1, 'include_zero' => false, 'email' => ''],
                'operational_digest' => ['mode' => 'digest', 'threshold' => 0, 'include_zero' => true, 'email' => ''],
            ],
            'default_alert_email' => 'ops@example.com',
        ]);
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 4]);
        $execution = app(ReportDigestOutbox::class)->create($store, CarbonImmutable::today());
        $execution->reportRun->forceFill(['status' => ReportRunStatus::Running, 'started_at' => now()->subMinutes($startedMinutesAgo)])->save();

        return [$store, $execution];
    }
}
