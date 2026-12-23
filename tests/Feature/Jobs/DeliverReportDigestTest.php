<?php

namespace Tests\Feature\Jobs;

use App\Application\Notifications\ReportNotifier;
use App\Jobs\DeliverReportDigest;
use App\Models\ReportDigestDelivery;
use App\Models\ReportDigestExecution;
use App\Models\Store;
use App\Notifications\ReportDigestNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

class DeliverReportDigestTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const array AUDIT_SECTION = ['tool' => 'run_audit', 'rows' => 4];

    private const array EMAIL_SECTION = ['tool' => 'email_check', 'rows' => 7];

    private function execution(): ReportDigestExecution
    {
        $store = Store::factory()->create([
            'default_alert_email' => 'ops@example.com',
            'email_rules' => [
                'run_audit' => ['mode' => 'digest', 'threshold' => 1, 'include_zero' => false, 'email' => ''],
                'email_check' => ['mode' => 'digest', 'threshold' => 1, 'include_zero' => false, 'email' => 'second@example.com'],
            ],
        ]);

        return ReportDigestExecution::create([
            'store_id' => $store->id, 'day' => today()->toDateString(), 'revision' => 1, 'status' => 'ready',
            'sections' => [self::AUDIT_SECTION, self::EMAIL_SECTION],
        ]);
    }

    /** @param list<array{tool: string, rows: int}> $sections */
    private function delivery(ReportDigestExecution $execution, string $recipient, array $sections, string $status = 'pending'): ReportDigestDelivery
    {
        return ReportDigestDelivery::create([
            'report_digest_execution_id' => $execution->id, 'recipient_key' => hash('sha256', $recipient),
            'recipient' => $recipient, 'sections' => $sections, 'status' => $status,
        ]);
    }

    public function test_each_recipient_receives_only_their_sections_once_even_when_jobs_run_twice(): void
    {
        Notification::fake();
        $execution = $this->execution();
        $first = $this->delivery($execution, 'ops@example.com', [self::AUDIT_SECTION]);
        $second = $this->delivery($execution, 'second@example.com', [self::EMAIL_SECTION]);

        foreach ([$first, $second, $first, $second] as $delivery) {
            DeliverReportDigest::dispatchSync($delivery->id);
        }

        Notification::assertSentOnDemandTimes(ReportDigestNotification::class, 2);
        Notification::assertSentOnDemand(ReportDigestNotification::class, fn (ReportDigestNotification $notice, array $channels, object $notifiable): bool => $notifiable->routes['mail'] === 'ops@example.com' && $notice->sections === [self::AUDIT_SECTION]);
        Notification::assertSentOnDemand(ReportDigestNotification::class, fn (ReportDigestNotification $notice, array $channels, object $notifiable): bool => $notifiable->routes['mail'] === 'second@example.com' && $notice->sections === [self::EMAIL_SECTION]);
        $this->assertSame('processed', $first->fresh()->status);
        $this->assertSame('processed', $second->fresh()->status);
        $this->assertNotNull($first->fresh()->started_at);
    }

    public function test_a_failed_send_is_marked_ambiguous_and_a_requeued_job_does_not_resend_it(): void
    {
        Notification::fake();
        $execution = $this->execution();
        $failing = $this->delivery($execution, 'ops@example.com', [self::AUDIT_SECTION]);
        $healthy = $this->delivery($execution, 'second@example.com', [self::EMAIL_SECTION]);
        $this->partialMock(ReportNotifier::class)->shouldReceive('deliverDigest')->once()->andThrow(new RuntimeException('SMTP dropped the connection'));

        try {
            DeliverReportDigest::dispatchSync($failing->id);
            $this->fail('The delivery failure must be reported.');
        } catch (RuntimeException $exception) {
            $this->assertSame('SMTP dropped the connection', $exception->getMessage());
        }
        $this->forgetMock(ReportNotifier::class);
        DeliverReportDigest::dispatchSync($failing->id);
        DeliverReportDigest::dispatchSync($healthy->id);

        $this->assertSame('ambiguous', $failing->fresh()->status);
        $this->assertSame('processed', $healthy->fresh()->status);
        Notification::assertSentOnDemandTimes(ReportDigestNotification::class, 1);
        Notification::assertSentOnDemand(ReportDigestNotification::class, fn (ReportDigestNotification $notice, array $channels, object $notifiable): bool => $notifiable->routes['mail'] === 'second@example.com');
    }

    public function test_a_delivery_already_being_sent_is_left_alone(): void
    {
        Notification::fake();
        $delivery = $this->delivery($this->execution(), 'ops@example.com', [self::AUDIT_SECTION], 'sending');

        DeliverReportDigest::dispatchSync($delivery->id);

        Notification::assertNothingSent();
        $this->assertSame('sending', $delivery->fresh()->status);
    }

    public function test_a_recipient_whose_rule_no_longer_matches_is_skipped_without_an_email(): void
    {
        Notification::fake();
        $execution = $this->execution();
        $execution->store->update(['email_rules' => ['run_audit' => ['mode' => 'immediate', 'threshold' => 1, 'include_zero' => false, 'email' => '']]]);
        $delivery = $this->delivery($execution, 'ops@example.com', [self::AUDIT_SECTION]);

        DeliverReportDigest::dispatchSync($delivery->id);

        Notification::assertNothingSent();
        $this->assertSame('skipped', $delivery->fresh()->status);
    }

    public function test_a_missing_delivery_is_ignored(): void
    {
        Notification::fake();

        DeliverReportDigest::dispatchSync(999);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('report_digest_deliveries', 0);
    }
}
