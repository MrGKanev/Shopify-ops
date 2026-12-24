<?php

namespace Tests\Feature;

use App\Enums\IssueStatus;
use App\Jobs\ProcessShopifyWebhookEvent;
use App\Models\OrderObservation;
use App\Models\Store;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class ProcessShopifyWebhookEventTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_refund_and_dispute_events_create_prioritised_triage_issues(): void
    {
        $store = Store::factory()->create();
        $refund = WebhookEvent::factory()->for($store)->create(['topic' => 'refunds/create', 'subject_id' => '1001']);
        $dispute = WebhookEvent::factory()->for($store)->create(['topic' => 'disputes/create', 'subject_id' => '1002']);

        ProcessShopifyWebhookEvent::dispatchSync($refund->getKey());
        ProcessShopifyWebhookEvent::dispatchSync($dispute->getKey());

        $this->assertDatabaseHas('operational_issues', ['store_id' => $store->getKey(), 'reference' => '1001', 'priority' => 'high']);
        $this->assertDatabaseHas('operational_issues', ['store_id' => $store->getKey(), 'reference' => '1002', 'priority' => 'urgent']);
        $this->assertSame('processed', $refund->fresh()->status);
        $this->assertSame('processed', $dispute->fresh()->status);
    }

    public function test_an_event_pruned_before_processing_is_skipped_without_failing(): void
    {
        $event = WebhookEvent::factory()->create(['topic' => 'refunds/create']);
        $eventId = $event->getKey();
        $event->delete();
        $job = (new ProcessShopifyWebhookEvent($eventId))->withFakeQueueInteractions();

        app()->call([$job, 'handle']);

        $job->assertNotFailed();
        $this->assertDatabaseCount('operational_issues', 0);
        $this->assertDatabaseCount('order_observations', 0);
    }

    public function test_other_events_are_recorded_as_processed_without_creating_an_issue(): void
    {
        $event = WebhookEvent::factory()->create(['topic' => 'orders/updated']);

        ProcessShopifyWebhookEvent::dispatchSync($event->getKey());

        $this->assertSame('processed', $event->fresh()->status);
        $this->assertDatabaseCount('operational_issues', 0);
    }

    public function test_order_history_survives_webhook_pruning_and_backfill_is_idempotent(): void
    {
        $event = WebhookEvent::factory()->create(['topic' => 'orders/updated', 'payload' => [
            'id' => 1001, 'name' => '#1001', 'financial_status' => 'paid', 'email' => 'private@example.test',
            'line_items' => [['sku' => 'TEE', 'quantity' => 2, 'properties' => [['value' => 'private']]]],
        ]]);
        $this->artisan('ops:backfill-order-observations')->expectsOutput('Saved 1 order observations.')->assertSuccessful();
        ProcessShopifyWebhookEvent::dispatchSync($event->id);
        $event->update(['payload' => [], 'payload_pruned_at' => now()]);
        $this->artisan('ops:backfill-order-observations')->expectsOutput('Saved 0 order observations.')->assertSuccessful();

        $observation = OrderObservation::query()->sole();
        $this->assertSame($event->store_id, $observation->store_id);
        $this->assertSame('1001', $observation->order_number);
        $this->assertSame(['name' => '#1001', 'financial_status' => 'paid', 'line_items' => [['sku' => 'TEE', 'quantity' => 2]]], $observation->summary);
        $this->assertStringNotContainsString('paid', $observation->getRawOriginal('summary'));
    }

    public function test_terminal_failure_records_only_the_exception_category(): void
    {
        $event = WebhookEvent::factory()->create();

        (new ProcessShopifyWebhookEvent($event->getKey()))->failed(new RuntimeException('private details'));

        $this->assertDatabaseHas('webhook_events', ['id' => $event->getKey(), 'status' => 'failed', 'error_category' => RuntimeException::class]);
    }

    public function test_a_redelivered_job_does_not_count_the_event_again_or_reopen_a_resolved_issue(): void
    {
        $event = WebhookEvent::factory()->create(['topic' => 'refunds/create', 'subject_id' => '1001']);
        ProcessShopifyWebhookEvent::dispatchSync($event->getKey());
        $issue = $event->store->operationalIssues()->sole();
        $issue->update(['status' => IssueStatus::Resolved]);

        ProcessShopifyWebhookEvent::dispatchSync($event->getKey());

        $this->assertSame([IssueStatus::Resolved, 1], [$issue->refresh()->status, $issue->occurrences]);
    }
}
