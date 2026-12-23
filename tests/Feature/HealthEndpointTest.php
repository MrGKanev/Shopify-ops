<?php

namespace Tests\Feature;

use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class HealthEndpointTest extends TestCase
{
    public function test_health_endpoint_reports_that_the_application_is_available(): void
    {
        Event::fake([DiagnosingHealth::class]);

        $this->get('/up')->assertOk()->assertSeeText('Application up');

        Event::assertDispatched(DiagnosingHealth::class);
    }
}
