<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Routing\Route;
use Tests\TestCase;

class RouteAuthorizationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_every_report_and_admin_route_has_its_required_gate(): void
    {
        $missing = [];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();
            $gate = match (true) {
                in_array($name, ['jobs.retry', 'jobs.destroy'], true) => 'can:manage-administration',
                str_starts_with($name, 'reports.') => 'can:run-audits',
                str_starts_with($name, 'admin.') => 'can:manage-administration',
                in_array($name, ['ignored-orders.store', 'ignored-orders.bulk-destroy', 'ignored-orders.import', 'ignored-orders.destroy', 'print-queue.index', 'print-queue.dimensions', 'print-queue.store', 'print-queue.clear', 'print-queue.destroy', 'orders.push.create', 'orders.push.preview', 'orders.push.store', 'orders.note.update'], true) => 'can:run-audits',
                default => null,
            };
            if ($gate && ! $this->hasMiddleware($route, $gate)) {
                $missing[] = $name;
            }
        }

        $this->assertSame([], $missing);
    }

    /**
     * Form requests do not repeat the gate, so a store route without one is open to every member of the store.
     * Such routes must be listed here on purpose.
     */
    public function test_store_routes_without_a_gate_are_the_listed_viewer_routes(): void
    {
        $viewerRoutes = [
            'customers.lookup', 'customers.lookup.store', 'dashboard', 'metafields.index', 'metafields.lookup', 'metafields.search',
            'orders.compare', 'orders.lookup', 'orders.packing-slip', 'orders.packing-slip.store', 'orders.spot-check', 'orders.spot-check.store',
            'orders.tag-search', 'orders.tag-search.store', 'orders.timeline', 'orders.tracking', 'orders.tracking.store',
            'push-logs.index', 'run-logs.index', 'two-factor.settings',
        ];
        $ungated = [];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            if (in_array('active.store', $middleware, true) && ! $this->hasMiddleware($route, 'can:run-audits') && ! $this->hasMiddleware($route, 'can:manage-administration')) {
                $ungated[] = (string) $route->getName();
            }
        }

        sort($ungated);
        sort($viewerRoutes);
        $this->assertSame($viewerRoutes, $ungated);
    }

    public function test_viewer_cannot_submit_a_report(): void
    {
        $viewer = User::factory()->create();
        $viewer->stores()->attach(Store::factory()->create());

        $this->actingAs($viewer)->post('/reports/email-check')->assertForbidden();
    }

    private function hasMiddleware(Route $route, string $expected): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if ($middleware === $expected || str_ends_with($middleware, ':'.substr($expected, 4))) {
                return true;
            }
        }

        return false;
    }
}
