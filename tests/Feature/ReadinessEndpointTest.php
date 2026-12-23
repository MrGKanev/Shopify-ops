<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ReadinessEndpointTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_readiness_returns_unavailable_when_cache_fails_after_the_probe(): void
    {
        config()->set('queue.default', 'database');
        Cache::shouldReceive('put')->once()->andReturnTrue();
        Cache::shouldReceive('pull')->once()->andReturnTrue();
        Cache::shouldReceive('get')->once()->andThrow(new \RuntimeException('cache unavailable'));

        $this->getJson('/ready')->assertStatus(503)
            ->assertJsonPath('status', 'not_ready')
            ->assertJsonPath('checks.cache', false)
            ->assertJsonPath('checks.worker', false)
            ->assertJsonPath('checks.scheduler', false);
    }

    public function test_readiness_reports_database_and_queue_configuration(): void
    {
        config()->set('queue.default', 'sync');
        Cache::put('health:checks:schedule:latestHeartbeatAt', now()->timestamp);

        $this->getJson('/ready')->assertOk()->assertExactJson([
            'status' => 'ready',
            'checks' => ['database' => true, 'cache' => true, 'queue' => true, 'worker' => true, 'scheduler' => true],
        ]);
    }

    public function test_readiness_returns_service_unavailable_for_missing_queue_configuration(): void
    {
        config()->set('queue.default', '');

        $this->getJson('/ready')->assertStatus(503)->assertJsonPath('status', 'not_ready')->assertJsonPath('checks.queue', false);
    }

    public function test_readiness_requires_a_fresh_worker_heartbeat_for_async_queues(): void
    {
        config()->set('queue.default', 'database');
        Cache::put('health:checks:queue:latestHeartbeatAt.default', now()->subMinutes(10)->timestamp);
        Cache::put('health:checks:schedule:latestHeartbeatAt', now()->timestamp);

        $this->getJson('/ready')->assertStatus(503)->assertJsonPath('checks.worker', false);

        Cache::put('health:checks:queue:latestHeartbeatAt.default', now()->timestamp);
        $this->getJson('/ready')->assertOk()->assertJsonPath('checks.worker', true);
    }

    public function test_readiness_requires_a_fresh_scheduler_heartbeat(): void
    {
        config()->set('queue.default', 'sync');
        Cache::put('health:checks:schedule:latestHeartbeatAt', now()->subMinutes(6)->timestamp);

        $this->getJson('/ready')->assertStatus(503)->assertJsonPath('checks.scheduler', false);
    }

    public function test_public_health_endpoints_are_throttled_per_client(): void
    {
        config()->set('queue.default', 'sync');

        foreach (range(1, 60) as $attempt) {
            $this->getJson('/ready');
        }

        $this->getJson('/ready')->assertTooManyRequests();
        $this->get('/status')->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->get('/status')->assertSuccessful();
    }
}
