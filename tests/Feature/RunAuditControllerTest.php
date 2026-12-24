<?php

namespace Tests\Feature;

use App\Application\Reports\QueuedReportRunner;
use App\Enums\ReportRunStatus;
use App\Integrations\Shopify\Contracts\ShopifyOrders;
use App\Jobs\RunQueuedReport;
use App\Models\Store;
use App\Models\User;
use App\Notifications\AuditFinishedNotification;
use App\Notifications\Channels\DiscordWebhookChannel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\Channels\SlackWebhookChannel;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\Support\ShipStationFixtures;
use Tests\Support\ShopifyFixtures;
use Tests\TestCase;

class RunAuditControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_validation_and_configuration(): void
    {
        [$operator] = $this->userWithStore(true);
        $this->actingAs($operator)->post('/reports/run-audit', ['start_date' => 'bad', 'end_date' => '2026-06-30'])->assertSessionHasErrors('start_date');
        [$operator] = $this->userWithStore(true, ['shopify_access_token' => '']);
        $this->actingAs($operator)->post('/reports/run-audit', $this->input())->assertOk()->assertSeeText('credentials are required');
    }

    public function test_it_runs_records_and_renders_a_safe_summary(): void
    {
        Notification::fake();
        config()->set('services.slack.notifications.webhook_url', 'https://hooks.slack.com/services/T/B/test');
        config()->set('services.discord.notifications.webhook_url', 'https://discord.com/api/webhooks/1/test');
        $this->travelTo('2026-12-22 23:30:00');
        [$operator, $store] = $this->userWithStore(true, ['store_number' => '42', 'shopify_timezone' => 'Europe/Sofia']);
        $client = ShipStationFixtures::bindClient(2);
        $client->shouldReceive('fetchAllOrders')->twice()->with('2026-06-01', '2026-07-07')->andReturn([ShipStationFixtures::lookupOrder(1, '1001')]);
        $gateway = Mockery::mock(ShopifyOrders::class);
        $gateway->shouldReceive('itemMismatchCandidates')->twice()->with(Mockery::on(fn (Store $candidate): bool => $candidate->is($store)), '2026-06-01', '2026-06-30')->andReturn(ShopifyFixtures::history([
            ['name' => '#1001', 'financial_status' => 'paid', 'total_price' => 10],
            ['name' => '<script>', 'financial_status' => 'paid', 'total_price' => 20],
        ], true, 100));
        $gateway->shouldReceive('onHoldFulfillmentCandidates')->twice()->andReturn(['fulfillment_orders' => [], 'pages' => 1, 'truncated' => false]);
        $this->app->instance(ShopifyOrders::class, $gateway);

        $this->actingAs($operator)->post('/reports/run-audit', $this->input())->assertOk()->assertSeeText('2 Shopify orders · 1 missing')->assertSeeText('data was truncated')->assertDontSee('<script>', false)->assertSee(route('ignored-orders.bulk-store'), false)->assertSee('name="order_numbers[]"', false);
        $this->assertDatabaseHas('run_logs', ['store_id' => $store->getKey(), 'tool' => 'run_audit', 'status' => 'issues_found', 'rows_found' => 1]);
        $this->assertTrue($store->auditSnapshots()->where('tool', 'run_audit')->whereDate('report_date', '2026-12-23')->where('rows_found', 1)->exists());
        $this->actingAs($operator)->post('/reports/run-audit', $this->input())->assertOk()->assertSeeText('2 Shopify orders · 1 missing');
        $this->assertSame(1, $store->auditSnapshots()->count());
        Notification::assertSentOnDemand(AuditFinishedNotification::class, fn (AuditFinishedNotification $notification, array $channels): bool => $channels === [SlackWebhookChannel::class, DiscordWebhookChannel::class]);
    }

    public function test_it_shows_the_inline_duplicates_panel(): void
    {
        [$operator] = $this->userWithStore(true, ['store_number' => '42']);
        $client = ShipStationFixtures::bindClient(1);
        $client->shouldReceive('fetchAllOrders')->once()->andReturn([]);
        $gateway = Mockery::mock(ShopifyOrders::class);
        $gateway->shouldReceive('itemMismatchCandidates')->once()->andReturn(ShopifyFixtures::history([
            ['name' => '#1001', 'email' => 'a@example.com', 'financial_status' => 'paid', 'total_price' => '50.00', 'created_at' => '2026-06-01T10:00:00Z'],
            ['name' => '#1002', 'email' => 'a@example.com', 'financial_status' => 'paid', 'total_price' => '50.00', 'created_at' => '2026-06-01T10:10:00Z'],
        ]));
        $gateway->shouldReceive('onHoldFulfillmentCandidates')->once()->andReturn(['fulfillment_orders' => [], 'pages' => 1, 'truncated' => false]);
        $this->app->instance(ShopifyOrders::class, $gateway);

        $this->actingAs($operator)->post('/reports/run-audit', $this->input())->assertOk()->assertSeeText('1 potential duplicate detected')->assertSeeText('#1002, #1001');
    }

    public function test_it_shows_the_ok_state_when_nothing_is_missing(): void
    {
        Notification::fake();
        [$operator, $store] = $this->userWithStore(true, ['store_number' => '42']);
        $client = ShipStationFixtures::bindClient(1);
        $client->shouldReceive('fetchAllOrders')->once()->andReturn([ShipStationFixtures::lookupOrder(1, '1001')]);
        $gateway = Mockery::mock(ShopifyOrders::class);
        $gateway->shouldReceive('itemMismatchCandidates')->once()->andReturn(ShopifyFixtures::history([
            ['name' => '#1001', 'financial_status' => 'paid', 'total_price' => 10],
        ]));
        $gateway->shouldReceive('onHoldFulfillmentCandidates')->once()->andReturn(['fulfillment_orders' => [], 'pages' => 1, 'truncated' => false]);
        $this->app->instance(ShopifyOrders::class, $gateway);

        $this->actingAs($operator)->post('/reports/run-audit', $this->input())->assertOk()->assertSeeText('Every eligible Shopify order was found in ShipStation.');
        $this->assertDatabaseHas('run_logs', ['store_id' => $store->getKey(), 'tool' => 'run_audit', 'status' => 'ok', 'rows_found' => 0]);
    }

    public function test_it_queues_the_same_audit_and_hides_failures(): void
    {
        Queue::fake();
        [$operator, $store] = $this->userWithStore(true);
        $this->actingAs($operator)->post('/reports/run-audit/queue', $this->input())->assertRedirect()->assertSessionHas('status', 'Audit queued.');
        $run = $store->reportRuns()->sole();
        $this->assertSame(['run_audit', ReportRunStatus::Queued, '2026-06-30'], [$run->tool, $run->status, $run->end_date?->toDateString()]);
        Queue::assertPushed(RunQueuedReport::class, fn (RunQueuedReport $job): bool => $job->reportRunId === $run->id);
        $this->post('/reports/run-audit/queue', $this->input())->assertRedirect()->assertSessionHas('status', 'Audit is already queued.');
        $this->assertSame(1, $store->reportRuns()->count());

        ShipStationFixtures::bindFailure(new RuntimeException('secret-token'));
        $this->actingAs($operator)->post('/reports/run-audit', $this->input())->assertOk()->assertSeeText('could not be completed')->assertDontSeeText('secret-token');
        $this->assertDatabaseHas('run_logs', ['store_id' => $store->getKey(), 'tool' => 'run_audit', 'status' => 'error', 'error' => 'Audit failed.']);
    }

    public function test_running_audits_block_the_same_range_but_not_other_ranges_or_stores(): void
    {
        Queue::fake([RunQueuedReport::class]);
        [$operator, $store] = $this->userWithStore(true);
        [$otherOperator, $otherStore] = $this->userWithStore(true);
        $this->actingAs($operator)->post('/reports/run-audit/queue', $this->input())->assertRedirect();
        $store->reportRuns()->sole()->update(['status' => ReportRunStatus::Running]);

        $this->post('/reports/run-audit/queue', $this->input())->assertSessionHas('status', 'Audit is already queued.');
        $this->post('/reports/run-audit/queue', ['start_date' => '2026-06-02', 'end_date' => '2026-06-30'])->assertSessionHas('status', 'Audit queued.');
        $this->actingAs($otherOperator)->post('/reports/run-audit/queue', $this->input())->assertSessionHas('status', 'Audit queued.');

        $this->assertSame(2, $store->reportRuns()->count());
        $this->assertSame(1, $otherStore->reportRuns()->count());
        Queue::assertPushed(RunQueuedReport::class, 3);
    }

    public function test_a_queue_dispatch_failure_marks_the_audit_failed_so_it_can_be_retried(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue unavailable'));

        $this->actingAs($operator)->post('/reports/run-audit/queue', $this->input())->assertInternalServerError();

        $run = $store->reportRuns()->sole();
        $this->assertSame(ReportRunStatus::Failed, $run->status);
        $this->assertNotNull($run->finished_at);
        $this->assertNotNull(app(QueuedReportRunner::class)->createAuditRun($store, '2026-06-01', '2026-06-30', $operator->id));
    }

    private function input(): array
    {
        return ['start_date' => '2026-06-01', 'end_date' => '2026-06-30'];
    }

    /** @return array{User,Store} */
}
