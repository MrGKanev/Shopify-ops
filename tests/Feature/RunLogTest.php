<?php

namespace Tests\Feature;

use App\Application\Reports\RecordRun;
use App\Models\Store;
use App\Models\User;
use App\Notifications\Channels\DiscordWebhookChannel;
use App\Notifications\ScanFinishedNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\Channels\SlackWebhookChannel;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RunLogTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_search_rejects_an_array_query(): void
    {
        [$user] = $this->userWithStore();

        $this->actingAs($user)->get('/run-logs?q[]=bad')->assertSessionHasErrors('q');
    }

    public function test_recorder_preserves_history_and_page_is_store_scoped(): void
    {
        $store = Store::factory()->create();
        $foreign = Store::factory()->create();
        $user = User::factory()->create();
        $user->stores()->attach($store);
        $recorder = app(RecordRun::class);
        for ($index = 0; $index < 501; $index++) {
            $recorder->handle($store, ['tool' => "scan-{$index}"]);
        }
        $recorder->handle($foreign, ['tool' => 'secret']);

        $this->assertSame(501, $store->runLogs()->count());
        $this->assertDatabaseHas('run_logs', ['store_id' => $store->id, 'tool' => 'scan-0']);
        $latest = $store->runLogs()->latest('id')->firstOrFail();
        $this->assertSame(['ok', '', null], [$latest->status, $latest->error, $latest->duration_seconds]);
        $this->actingAs($user)->get('/run-logs')->assertOk()->assertSeeText('scan-500')->assertDontSeeText('secret')->assertDontSee('<script>', false);
    }

    public function test_page_filters_by_date_range(): void
    {
        $store = Store::factory()->create();
        $user = User::factory()->create();
        $user->stores()->attach($store);
        $recorder = app(RecordRun::class);
        $this->travelTo('2026-01-10 12:00:00');
        $recorder->handle($store, ['tool' => 'old-scan']);
        $this->travelTo('2026-02-10 12:00:00');
        $recorder->handle($store, ['tool' => 'new-scan']);

        $this->actingAs($user)->get('/run-logs?from=2026-02-01&to=2026-02-10')
            ->assertOk()->assertSeeText('new-scan')->assertDontSeeText('old-scan');
        $this->actingAs($user)->get('/run-logs?to=2026-01-31')
            ->assertOk()->assertSeeText('old-scan')->assertDontSeeText('new-scan');
        $this->actingAs($user)->get('/run-logs?from=2026-02-10&to=2026-01-01')->assertSessionHasErrors('to');
    }

    public function test_page_requires_authentication(): void
    {
        $this->get('/run-logs')->assertRedirect(route('login'));
    }

    public function test_q_filters_by_tool_status_or_error(): void
    {
        $store = Store::factory()->create();
        $user = User::factory()->create();
        $user->stores()->attach($store);
        $recorder = app(RecordRun::class);
        $recorder->handle($store, ['tool' => 'address_check', 'status' => 'ok']);
        $recorder->handle($store, ['tool' => 'run_audit', 'status' => 'error', 'error' => 'Audit failed.']);

        $this->actingAs($user)->get('/run-logs?q=address')->assertOk()->assertSeeText('address_check')->assertDontSeeText('run_audit');
        $this->actingAs($user)->get('/run-logs?q=Audit+failed')->assertOk()->assertSeeText('run_audit')->assertDontSeeText('address_check');
    }

    public function test_scan_rules_dispatch_only_at_threshold(): void
    {
        Notification::fake();
        config()->set('services.slack.notifications.webhook_url', 'https://hooks.slack.com/services/T/B/test');
        config()->set('services.discord.notifications.webhook_url', 'https://discord.com/api/webhooks/1/test');
        $store = Store::factory()->create(['slack_rules' => ['audit_enabled' => true, 'audit_min_missing' => 0, 'include_zero_audit' => true, 'scan_enabled' => true, 'scan_min_rows' => 2, 'mentions' => 'U012ABC3DE'], 'discord_rules' => ['audit_enabled' => true, 'audit_min_missing' => 0, 'include_zero_audit' => true, 'scan_enabled' => true, 'scan_min_rows' => 2]]);
        $recorder = app(RecordRun::class);
        $recorder->handle($store, ['tool' => 'scan_test', 'rows_found' => 1]);
        $recorder->handle($store, ['tool' => 'scan_test', 'rows_found' => 2]);
        $recorder->handle($store, ['tool' => 'scan_test', 'rows_found' => 3, 'status' => 'error']);

        Notification::assertSentOnDemandTimes(ScanFinishedNotification::class, 1);
        Notification::assertSentOnDemand(ScanFinishedNotification::class, fn (ScanFinishedNotification $notification, array $channels): bool => $notification->rows === 2 && $channels === [SlackWebhookChannel::class, DiscordWebhookChannel::class]);
    }
}
