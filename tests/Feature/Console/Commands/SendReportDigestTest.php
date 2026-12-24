<?php

namespace Tests\Feature\Console\Commands;

use App\Application\Notifications\ReportDigestOutbox;
use App\Application\Notifications\ReportNotifier;
use App\Application\Reports\QueuedReportRunner;
use App\Application\Reports\ReportResult;
use App\Application\Reports\RunOperationalDigest;
use App\Enums\ReportRunStatus;
use App\Jobs\BuildOperationalDigestEmail;
use App\Jobs\RunQueuedReport;
use App\Models\ReportDigestDelivery;
use App\Models\ReportDigestExecution;
use App\Models\RunLog;
use App\Models\Store;
use App\Notifications\ReportDigestNotification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class SendReportDigestTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** 08:30 in UTC, the send hour of stores without a Shopify timezone. */
    private const string SEND_TIME = '2026-10-28 08:30:00 UTC';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(self::SEND_TIME);
    }

    /** @return array<string, array<string, mixed>> */
    private function digestRules(array $overrides = []): array
    {
        return ['run_audit' => ['mode' => 'digest', 'threshold' => 1, 'include_zero' => false, 'email' => ''], ...$overrides];
    }

    private function store(array $rules, ?string $defaultEmail = 'ops@example.com'): Store
    {
        return Store::factory()->create(['email_rules' => $rules, 'default_alert_email' => $defaultEmail]);
    }

    public function test_todays_matching_runs_are_sent_to_the_rule_recipient(): void
    {
        Notification::fake();
        $store = $this->store($this->digestRules());
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 4]);

        $this->artisan('reports:email-digest')->assertExitCode(0);

        Notification::assertSentOnDemand(ReportDigestNotification::class, function (ReportDigestNotification $notification, array $channels, object $notifiable): bool {
            return $notification->sections === [['tool' => 'run_audit', 'rows' => 4]] && $notifiable->routes['mail'] === 'ops@example.com';
        });
    }

    public function test_each_store_is_sent_at_eight_in_its_shop_timezone_once_per_local_day(): void
    {
        Notification::fake();
        $sofia = $this->store($this->digestRules(), 'sofia@example.com');
        $sofia->forceFill(['shopify_timezone' => 'Europe/Sofia'])->save();
        $losAngeles = $this->store($this->digestRules(), 'la@example.com');
        $losAngeles->forceFill(['shopify_timezone' => 'America/Los_Angeles'])->save();
        foreach ([$sofia, $losAngeles] as $store) {
            RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 4]);
        }

        $this->travelTo('2026-10-28 05:00:00 UTC');
        $this->artisan('reports:email-digest')->assertSuccessful();
        Notification::assertNothingSent();

        $this->travelTo('2026-10-28 06:10:00 UTC');
        $this->artisan('reports:email-digest')->assertSuccessful();
        Notification::assertSentOnDemandTimes(ReportDigestNotification::class, 1);
        Notification::assertSentOnDemand(ReportDigestNotification::class, fn ($notice, $channels, $notifiable): bool => $notifiable->routes['mail'] === 'sofia@example.com');

        $this->travelTo('2026-10-28 15:10:00 UTC');
        $this->artisan('reports:email-digest')->assertSuccessful();
        $this->artisan('reports:email-digest')->assertSuccessful();
        Notification::assertSentOnDemandTimes(ReportDigestNotification::class, 2);
        Notification::assertSentOnDemand(ReportDigestNotification::class, fn ($notice, $channels, $notifiable): bool => $notifiable->routes['mail'] === 'la@example.com');
        $this->assertSame('2026-10-28', ReportDigestExecution::query()->where('store_id', $losAngeles->id)->sole()->day);
        $this->assertSame('2026-10-28', ReportDigestExecution::query()->where('store_id', $sofia->id)->sole()->day);
    }

    public function test_the_digest_window_and_day_key_follow_the_shop_local_day(): void
    {
        Notification::fake();
        $store = $this->store($this->digestRules());
        $store->forceFill(['shopify_timezone' => 'America/Los_Angeles'])->save();
        $this->travelTo('2026-10-28 08:00:00 UTC');
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 4]);
        $this->travelTo('2026-10-28 05:00:00 UTC');
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 9]);

        $this->travelTo('2026-10-28 15:30:00 UTC');
        $this->artisan('reports:email-digest')->assertSuccessful();

        Notification::assertSentOnDemand(ReportDigestNotification::class, fn (ReportDigestNotification $notification): bool => $notification->sections === [['tool' => 'run_audit', 'rows' => 4]]);
        $this->assertSame('2026-10-28', ReportDigestExecution::query()->sole()->day);
    }

    public function test_a_shop_ahead_of_utc_uses_its_own_date_as_the_day_key(): void
    {
        Notification::fake();
        $store = $this->store($this->digestRules());
        $store->forceFill(['shopify_timezone' => 'Pacific/Auckland'])->save();
        $this->travelTo('2026-10-28 19:05:00 UTC');
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 4]);

        $this->artisan('reports:email-digest')->assertSuccessful();

        Notification::assertSentOnDemandTimes(ReportDigestNotification::class, 1);
        $this->assertSame('2026-10-29', ReportDigestExecution::query()->sole()->day);
        $this->assertStringStartsWith('2026-10-29', (string) $store->fresh()->report_digest_sent_on);
    }

    public function test_force_queues_the_digest_outside_the_send_hour(): void
    {
        Notification::fake();
        $store = $this->store($this->digestRules());
        $this->travelTo('2026-10-28 13:00:00 UTC');
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 4]);

        $this->artisan('reports:email-digest')->assertSuccessful();
        Notification::assertNothingSent();
        $this->artisan('reports:email-digest --force')->assertSuccessful();

        Notification::assertSentOnDemandTimes(ReportDigestNotification::class, 1);
    }

    public function test_old_failed_and_scheduled_runs_are_left_out_of_the_digest(): void
    {
        Notification::fake();
        $store = $this->store($this->digestRules());
        $this->travelTo(now()->subDay());
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 9]);
        $this->travelBack();
        $this->travelTo(self::SEND_TIME);
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'error', 'rows_found' => 7]);
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 5, 'meta' => ['report_schedule_id' => 3]]);

        $this->artisan('reports:email-digest')->assertExitCode(0);

        Notification::assertNothingSent();
    }

    public function test_future_runs_are_not_included_in_the_current_day_digest(): void
    {
        Notification::fake();
        $store = $this->store($this->digestRules());
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 2]);
        $future = RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 9]);
        $future->forceFill(['created_at' => today()->addDay()])->save();

        $this->artisan('reports:email-digest')->assertSuccessful();

        Notification::assertSentOnDemand(ReportDigestNotification::class, fn (ReportDigestNotification $notification): bool => $notification->sections === [['tool' => 'run_audit', 'rows' => 2]]);
    }

    public function test_runs_below_the_threshold_and_immediate_rules_are_not_digested(): void
    {
        Notification::fake();
        $store = $this->store($this->digestRules(['run_audit' => ['mode' => 'digest', 'threshold' => 10, 'include_zero' => false, 'email' => ''], 'email_check' => ['mode' => 'immediate', 'threshold' => 1, 'include_zero' => false, 'email' => '']]));
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 3]);
        RunLog::create(['store_id' => $store->id, 'tool' => 'email_check', 'status' => 'issues_found', 'rows_found' => 3]);

        $this->artisan('reports:email-digest')->assertExitCode(0);

        Notification::assertNothingSent();
    }

    public function test_a_store_without_any_recipient_sends_nothing(): void
    {
        Notification::fake();
        $store = $this->store($this->digestRules(), null);
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 4]);

        $this->artisan('reports:email-digest')->assertExitCode(0);

        Notification::assertNothingSent();
    }

    public function test_the_operational_digest_is_built_by_a_queued_job_instead_of_a_plain_digest_email(): void
    {
        Notification::fake();
        Queue::fake();
        $store = $this->store($this->digestRules(['operational_digest' => ['mode' => 'digest', 'threshold' => 0, 'include_zero' => true, 'email' => '']]));
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 2]);

        $this->artisan('reports:email-digest')->assertExitCode(0);

        Queue::assertPushedWithChain(RunQueuedReport::class, [BuildOperationalDigestEmail::class]);
        Queue::assertPushed(RunQueuedReport::class, fn (RunQueuedReport $job): bool => $job->reportRunId === $store->reportRuns()->sole()->id);
        Notification::assertNothingSent();
    }

    public function test_stores_without_email_rules_are_ignored(): void
    {
        Notification::fake();
        Queue::fake();
        Store::factory()->create(['email_rules' => null]);

        $this->artisan('reports:email-digest')->assertExitCode(0);

        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_a_second_run_on_the_same_day_sends_nothing_again_but_the_next_day_does(): void
    {
        Notification::fake();
        $store = $this->store($this->digestRules());
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 4]);

        $this->artisan('reports:email-digest')->assertExitCode(0);
        $this->artisan('reports:email-digest')->assertExitCode(0);

        Notification::assertSentOnDemandTimes(ReportDigestNotification::class, 1);

        $this->travel(1)->days();
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 2]);
        $this->artisan('reports:email-digest')->assertExitCode(0);

        Notification::assertSentOnDemandTimes(ReportDigestNotification::class, 2);
    }

    public function test_a_run_that_had_nothing_to_send_does_not_use_up_the_day(): void
    {
        Notification::fake();
        $store = $this->store($this->digestRules());

        $this->artisan('reports:email-digest')->assertExitCode(0);
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 4]);
        $this->artisan('reports:email-digest')->assertExitCode(0);

        Notification::assertSentOnDemandTimes(ReportDigestNotification::class, 1);
    }

    public function test_the_operational_digest_is_queued_once_a_day_and_again_after_it_failed(): void
    {
        Queue::fake();
        $store = $this->store(['operational_digest' => ['mode' => 'digest', 'threshold' => 1, 'include_zero' => false, 'email' => '']]);

        $this->artisan('reports:email-digest')->assertExitCode(0);
        $this->artisan('reports:email-digest')->assertExitCode(0);

        Queue::assertPushed(RunQueuedReport::class, 1);
        Queue::assertPushedWithChain(RunQueuedReport::class, [BuildOperationalDigestEmail::class]);

        $execution = ReportDigestExecution::query()->sole();
        $run = $store->reportRuns()->sole();
        (new BuildOperationalDigestEmail($store->id, $run->id, digestExecutionId: $execution->id, digestRevision: $execution->revision))->failed(null);
        $this->artisan('reports:email-digest')->assertExitCode(0);

        Queue::assertPushed(RunQueuedReport::class, 2);
        Queue::assertPushed(RunQueuedReport::class, fn (RunQueuedReport $job): bool => $job->reportRunId === $run->id);
        $this->assertSame(ReportRunStatus::Queued, $run->fresh()->status);
        $this->assertSame(1, $store->reportRuns()->count());
    }

    public function test_the_build_never_runs_a_queued_report_inline(): void
    {
        Notification::fake();
        Queue::fake();
        $store = $this->store(['operational_digest' => ['mode' => 'digest', 'threshold' => 0, 'include_zero' => true, 'email' => '']]);
        $execution = app(ReportDigestOutbox::class)->create($store, CarbonImmutable::today());
        $this->mock(RunOperationalDigest::class)->shouldNotReceive('handle');

        (new BuildOperationalDigestEmail($store->id, $execution->report_run_id, digestExecutionId: $execution->id, digestRevision: $execution->revision))->handle(app(ReportNotifier::class));

        $this->assertSame('pending', $execution->fresh()->status);
        $this->assertSame(ReportRunStatus::Queued, $execution->reportRun->fresh()->status);
        Notification::assertNothingSent();
    }

    public function test_recovery_builds_the_email_without_rerunning_a_report_whose_job_died(): void
    {
        Notification::fake();
        Queue::fake();
        $store = $this->store($this->digestRules([
            'operational_digest' => ['mode' => 'digest', 'threshold' => 0, 'include_zero' => true, 'email' => ''],
        ]));
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'ok', 'rows_found' => 4]);
        $outbox = app(ReportDigestOutbox::class);
        $execution = $outbox->create($store, CarbonImmutable::today());
        $outbox->dispatch($execution);
        (new RunQueuedReport($execution->report_run_id))->failed(new RuntimeException('Worker timed out'));

        $this->travel(11)->minutes();
        $this->artisan('reports:email-digest --recover')->assertSuccessful();

        Queue::assertPushed(RunQueuedReport::class, 1);
        Queue::assertPushed(BuildOperationalDigestEmail::class, fn (BuildOperationalDigestEmail $job): bool => $job->digestExecutionId === $execution->id);
        $this->assertSame(ReportRunStatus::Failed, $execution->reportRun->fresh()->status);
    }

    public function test_operational_report_failure_without_an_email_releases_the_day(): void
    {
        Notification::fake();
        $store = $this->store(['operational_digest' => ['mode' => 'digest', 'threshold' => 1, 'include_zero' => false, 'email' => '']]);
        $this->mock(RunOperationalDigest::class)->shouldReceive('handle')->once()->andThrow(new RuntimeException('Report failed'));

        $this->artisan('reports:email-digest')->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertSame(ReportRunStatus::Failed, $store->reportRuns()->sole()->status);
        $this->assertNull($store->fresh()->report_digest_sent_on);
    }

    #[TestWith(['database'])]
    #[TestWith(['redis'])]
    public function test_recovery_after_midnight_delivers_each_recipient_once_even_when_a_job_is_requeued(string $driver): void
    {
        if ($driver === 'redis') {
            $port = getenv('DIGEST_TEST_REDIS_PORT');
            if ($port === false || $port === '') {
                $this->markTestSkipped('Set DIGEST_TEST_REDIS_PORT to an isolated local Redis instance.');
            }
            $prefix = 'report-digest-test:'.bin2hex(random_bytes(8)).':';
            config([
                'database.redis.client' => 'predis', 'database.redis.default.url' => null,
                'database.redis.default.host' => getenv('DIGEST_TEST_REDIS_HOST') ?: '127.0.0.1', 'database.redis.default.port' => (int) $port,
                'database.redis.default.username' => null, 'database.redis.default.password' => null,
                'database.redis.default.database' => 0,
                'database.redis.options.prefix' => $prefix,
            ]);
            config(['database.redis.horizon' => config('database.redis.default')]);
            $this->beforeApplicationDestroyed(fn () => Redis::connection()->eval(
                "for _, key in ipairs(redis.call('keys', ARGV[1])) do redis.call('del', key) end",
                0,
                $prefix.'*',
            ));
        }
        config(['queue.default' => $driver, 'queue.connections.database.after_commit' => true]);
        Notification::fake();
        $store = $this->store($this->digestRules([
            'email_check' => ['mode' => 'digest', 'threshold' => 1, 'include_zero' => false, 'email' => 'second@example.com'],
        ]));
        foreach (['run_audit' => 4, 'email_check' => 7] as $tool => $rows) {
            RunLog::create(['store_id' => $store->id, 'tool' => $tool, 'status' => 'ok', 'rows_found' => $rows]);
        }

        $outbox = app(ReportDigestOutbox::class);
        $day = CarbonImmutable::today();
        $execution = $outbox->create($store, $day);
        $this->assertNotNull($execution);
        $this->assertNull($outbox->create($store->fresh(), $day));
        $this->assertSame(0, Queue::connection($driver)->size('notifications'));

        $this->travel(1)->day();
        $this->artisan('reports:email-digest --recover')->assertSuccessful();
        $this->assertSame(2, Queue::connection($driver)->size('notifications'));
        $this->artisan('queue:work', ['connection' => $driver, '--queue' => 'notifications', '--once' => true])->assertSuccessful();
        Notification::assertSentOnDemandTimes(ReportDigestNotification::class, 1);

        $this->travel(11)->minutes();
        $this->artisan('reports:email-digest --recover')->assertSuccessful();
        $this->assertSame(2, Queue::connection($driver)->size('notifications'));
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->artisan('queue:work', ['connection' => $driver, '--queue' => 'notifications', '--once' => true])->assertSuccessful();
        }

        Notification::assertSentOnDemandTimes(ReportDigestNotification::class, 2);
        foreach (['ops@example.com' => ['tool' => 'run_audit', 'rows' => 4], 'second@example.com' => ['tool' => 'email_check', 'rows' => 7]] as $recipient => $section) {
            Notification::assertSentOnDemand(ReportDigestNotification::class, fn ($notice, $channels, $notifiable): bool => $notifiable->routes['mail'] === $recipient && $notice->sections === [$section]);
        }
        $this->assertSame(['processed', 'processed'], ReportDigestDelivery::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame($day->toDateString(), $execution->fresh()->day);
    }

    public function test_recovery_uses_the_completed_report_and_leaves_an_interrupted_send_for_review(): void
    {
        Notification::fake();
        Queue::fake();
        $store = $this->store($this->digestRules([
            'operational_digest' => ['mode' => 'digest', 'threshold' => 0, 'include_zero' => true, 'email' => ''],
        ]));
        $outbox = app(ReportDigestOutbox::class);
        $execution = $outbox->create($store, CarbonImmutable::today());
        $run = $execution->reportRun;
        $run->storeResult(new ReportResult(rows: [], scanned: 3));

        $this->mock(RunOperationalDigest::class)->shouldNotReceive('handle');
        $outbox->build($execution->id, $execution->revision, $run->id);
        $delivery = ReportDigestDelivery::query()->sole();
        $this->assertSame($run->id, ReportDigestExecution::query()->sole()->report_run_id);
        $this->assertSame('operational_digest', $delivery->sections[0]['tool']);

        $delivery->update(['status' => 'sending', 'started_at' => now()]);
        $this->travel(11)->minutes();
        $this->artisan('reports:email-digest --recover')->assertSuccessful();
        $this->artisan('reports:email-digest --status')->expectsOutputToContain('ambiguous')->assertSuccessful();
        $this->assertSame('ambiguous', $delivery->fresh()->status);
        $this->assertSame(1, $store->reportRuns()->count());
        Queue::assertCount(1);
        Notification::assertNothingSent();
    }

    public function test_legacy_daily_claim_is_respected_when_no_outbox_record_exists(): void
    {
        Notification::fake();
        $store = $this->store($this->digestRules());
        $this->assertTrue($store->claimReportDigest(today()->toDateString()));
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'ok', 'rows_found' => 4]);

        $this->artisan('reports:email-digest')->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertDatabaseCount('report_digest_executions', 0);
    }

    public function test_an_empty_day_can_be_reconsidered_without_rebuilding_its_completed_report(): void
    {
        Notification::fake();
        $store = $this->store($this->digestRules([
            'operational_digest' => ['mode' => 'digest', 'threshold' => 1, 'include_zero' => false, 'email' => ''],
        ]));
        $outbox = app(ReportDigestOutbox::class);
        $execution = $outbox->create($store, CarbonImmutable::today());
        $run = $execution->reportRun;
        $run->storeResult(new ReportResult(rows: [], scanned: 3));
        $this->mock(RunOperationalDigest::class)->shouldNotReceive('handle');

        $outbox->build($execution->id, $execution->revision, $run->id);
        $this->assertSame('empty', $execution->fresh()->status);
        Notification::assertNothingSent();
        RunLog::create(['store_id' => $store->id, 'tool' => 'run_audit', 'status' => 'ok', 'rows_found' => 4]);

        $this->artisan('reports:email-digest')->assertSuccessful();

        Notification::assertSentOnDemandTimes(ReportDigestNotification::class, 1);
        $this->assertSame($run->id, $store->reportRuns()->sole()->id);
        $this->assertSame([['tool' => 'run_audit', 'rows' => 4]], ReportDigestDelivery::query()->sole()->sections);
    }

    public function test_failed_report_creation_releases_the_claim_before_the_command_fails(): void
    {
        $store = $this->store(['operational_digest' => ['mode' => 'digest', 'threshold' => 1, 'include_zero' => false, 'email' => '']]);
        $this->mock(QueuedReportRunner::class)->shouldReceive('createRun')->once()->andThrow(new RuntimeException('Cannot create report'));

        try {
            $this->artisan('reports:email-digest')->run();
            $this->fail('The failed report creation must be reported.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Cannot create report', $exception->getMessage());
        }

        $this->assertNull($store->fresh()->report_digest_sent_on);
    }
}
