<?php

namespace Tests\Feature;

use App\Jobs\ProcessShopifyWebhookEvent;
use App\Models\Store;
use App\Models\WebhookEvent;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\RateLimiter;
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
    public function test_webhook_bursts_above_the_old_per_ip_limit_reach_the_store(): void
    {
        $store = Store::factory()->create(['slug' => 'acme', 'shopify_store' => 'acme', 'shopify_webhook_secret' => 'webhook-secret']);
        $body = '{"id":1234}';

        foreach (range(1, 130) as $attempt) {
            $this->call('POST', route('webhooks.shopify', $store->slug), [], [], [], $this->headers($body, 'wrong-secret'), $body)
                ->assertUnauthorized();
        }
    }

    public function test_webhook_rate_limit_is_counted_per_store_and_provider(): void
    {
        $acmeShopify = $this->webhookLimits('webhooks.shopify', '/webhooks/shopify/acme');
        $acmeShopifyAgain = $this->webhookLimits('webhooks.shopify', '/webhooks/shopify/acme');
        $otherShopify = $this->webhookLimits('webhooks.shopify', '/webhooks/shopify/other');
        $acmeShipStation = $this->webhookLimits('webhooks.shipstation', '/webhooks/shipstation/acme/token');

        $this->assertSame(1000, $acmeShopify[0]->maxAttempts);
        $this->assertSame($acmeShopify[0]->key, $acmeShopifyAgain[0]->key);
        $this->assertNotSame($acmeShopify[0]->key, $otherShopify[0]->key);
        $this->assertNotSame($acmeShopify[0]->key, $acmeShipStation[0]->key);
        $this->assertSame($acmeShopify[1]->key, $otherShopify[1]->key);
    }

    /** @return list<Limit> */
    private function webhookLimits(string $routeName, string $uri): array
    {
        $request = Request::create($uri, 'POST', server: ['REMOTE_ADDR' => '203.0.113.10']);
        $route = clone app('router')->getRoutes()->getByName($routeName);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);

        return RateLimiter::limiter('webhooks')($request);
    }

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
