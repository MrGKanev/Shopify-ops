<?php

namespace Tests\Feature;

use App\Jobs\ProcessShopifyWebhookEvent;
use App\Models\Store;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class ShopifyWebhookControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_late_job_failure_does_not_replace_a_successful_event_status(): void
    {
        $event = WebhookEvent::factory()->create(['status' => 'processed', 'error_category' => null]);

        (new ProcessShopifyWebhookEvent($event->id))->failed(new \RuntimeException('late failure'));

        $this->assertSame('processed', $event->fresh()->status);
        $this->assertNull($event->fresh()->error_category);
    }

    public function test_valid_signed_webhook_is_stored_once_with_encrypted_payload(): void
    {
        $store = Store::factory()->create(['slug' => 'acme', 'shopify_store' => 'acme', 'shopify_webhook_secret' => 'webhook-secret']);
        $body = json_encode(['id' => 1234, 'email' => 'private@example.com'], JSON_THROW_ON_ERROR);
        $headers = $this->headers($body, 'webhook-secret');

        $this->call('POST', route('webhooks.shopify', $store->slug), [], [], [], $headers, $body)->assertNoContent();
        $this->call('POST', route('webhooks.shopify', $store->slug), [], [], [], $headers, $body)->assertNoContent();

        $this->assertDatabaseCount('webhook_events', 1);
        $event = $store->webhookEvents()->sole();
        $this->assertSame('orders/updated', $event->topic);
        $this->assertSame('1234', $event->subject_id);
        $this->assertSame('private@example.com', $event->payload['email']);
        $this->assertStringNotContainsString('private@example.com', $event->getRawOriginal('payload'));
    }

    public function test_invalid_signature_wrong_shop_and_unconfigured_store_are_rejected(): void
    {
        $store = Store::factory()->create(['slug' => 'acme', 'shopify_store' => 'acme', 'shopify_webhook_secret' => 'correct-secret']);
        $body = json_encode(['id' => 1234], JSON_THROW_ON_ERROR);

        $this->call('POST', route('webhooks.shopify', $store->slug), [], [], [], $this->headers($body, 'wrong-secret'), $body)->assertUnauthorized();
        $this->call('POST', route('webhooks.shopify', $store->slug), [], [], [], [...$this->headers($body, 'correct-secret'), 'HTTP_X_SHOPIFY_SHOP_DOMAIN' => 'other.myshopify.com'], $body)->assertUnauthorized();

        $store->update(['shopify_webhook_secret' => null]);
        $this->call('POST', route('webhooks.shopify', $store->slug), [], [], [], $this->headers($body, 'correct-secret'), $body)->assertStatus(503);
        $this->assertDatabaseCount('webhook_events', 0);
    }

    public function test_signed_payload_must_be_a_json_object(): void
    {
        $store = Store::factory()->create(['slug' => 'acme', 'shopify_store' => 'acme', 'shopify_webhook_secret' => 'webhook-secret']);

        foreach (['"order"', '123', 'true', 'null', '[]', '{invalid'] as $body) {
            $this->call('POST', route('webhooks.shopify', $store->slug), [], [], [], $this->headers($body, 'webhook-secret'), $body)->assertBadRequest();
        }

        $this->assertDatabaseCount('webhook_events', 0);
    }

    public function test_webhook_can_be_redelivered_when_enqueueing_fails(): void
    {
        $store = Store::factory()->create(['slug' => 'acme', 'shopify_store' => 'acme', 'shopify_webhook_secret' => 'webhook-secret']);
        $body = '{"id":1234}';
        $headers = $this->headers($body, 'webhook-secret');
        Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('queue unavailable'));

        $this->call('POST', route('webhooks.shopify', $store->slug), [], [], [], $headers, $body)->assertInternalServerError();
        $this->assertDatabaseCount('webhook_events', 0);

        Bus::fake([ProcessShopifyWebhookEvent::class]);
        $this->call('POST', route('webhooks.shopify', $store->slug), [], [], [], $headers, $body)->assertNoContent();

        $this->assertDatabaseCount('webhook_events', 1);
        Bus::assertDispatched(ProcessShopifyWebhookEvent::class, fn (ProcessShopifyWebhookEvent $job): bool => $job->eventId === $store->webhookEvents()->sole()->id);
    }

    public function test_a_synchronous_job_failure_remains_available_for_admin_retry(): void
    {
        $store = Store::factory()->create(['slug' => 'acme', 'shopify_store' => 'acme', 'shopify_webhook_secret' => 'webhook-secret']);
        $body = '{"id":1234}';
        Bus::shouldReceive('dispatch')->once()->andReturnUsing(function (ProcessShopifyWebhookEvent $job): never {
            $job->failed(new \RuntimeException('processing failed'));

            throw new \RuntimeException('processing failed');
        });

        $this->call('POST', route('webhooks.shopify', $store->slug), [], [], [], $this->headers($body, 'webhook-secret'), $body)->assertInternalServerError();

        $this->assertSame('failed', $store->webhookEvents()->sole()->status);
    }

    /** @return array<string, string> */
    private function headers(string $body, string $secret): array
    {
        return [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SHOPIFY_HMAC_SHA256' => base64_encode(hash_hmac('sha256', $body, $secret, true)),
            'HTTP_X_SHOPIFY_SHOP_DOMAIN' => 'acme.myshopify.com',
            'HTTP_X_SHOPIFY_WEBHOOK_ID' => 'webhook-123',
            'HTTP_X_SHOPIFY_TOPIC' => 'orders/updated',
            'HTTP_X_SHOPIFY_API_VERSION' => '2026-07',
        ];
    }
}
