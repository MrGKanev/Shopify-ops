<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class StatusPageTest extends TestCase
{
    public function test_status_page_is_public_and_reports_operational_dependencies(): void
    {
        $this->travelTo('2026-09-07 12:30:00');
        Cache::put('health:checks:schedule:latestHeartbeatAt', now()->timestamp);
        $this->get('/status')->assertOk()
            ->assertSeeText('System status')
            ->assertSeeText('2026-09-07T12:30:00')
            ->assertSeeTextInOrder(['database', 'Operational', 'cache', 'Operational', 'queue', 'Operational', 'worker', 'Operational', 'scheduler', 'Operational'])
            ->assertDontSeeText('Needs attention')
            ->assertDontSeeText('Unavailable');
        $this->get('/ready')->assertOk()->assertJsonPath('status', 'ready');
    }

    public function test_status_page_flags_a_stale_scheduler_without_failing_the_request(): void
    {
        $this->travelTo('2026-09-07 12:30:00');
        Cache::put('health:checks:schedule:latestHeartbeatAt', now()->subMinutes(6)->timestamp);

        $this->get('/status')->assertOk()
            ->assertSeeText('Needs attention')
            ->assertSeeTextInOrder(['database', 'Operational', 'scheduler', 'Unavailable']);
    }
}
