<?php

namespace Tests\Feature;

use App\Application\Reports\LocalOperationsRollups;
use App\Application\Reports\RecordShipmentWeightDeclaration;
use App\Models\McpConnection;
use App\Models\OperationalIssue;
use App\Models\OrderObservation;
use App\Models\WarehouseReceipt;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class McpQuickReportsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_operator_can_run_presets_from_the_site_with_no_mcp_token(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        Http::preventStrayRequests();
        OperationalIssue::factory()->for($store)->create(['title' => 'Store case to review', 'due_date' => today()->subDay()]);
        OperationalIssue::factory()->create(['title' => 'Foreign case to review', 'due_date' => today()->subDay()]);
        app(RecordShipmentWeightDeclaration::class)->handle($store, '3210', '42', ['shipmentId' => 101]);

        $connection = McpConnection::factory()->for($store)->for($operator)->create([
            'account' => 'current', 'credentials' => ['authorization_id' => 'current-auth'],
        ]);
        $other = McpConnection::factory()->for($store)->create([
            'account' => 'other', 'credentials' => ['authorization_id' => 'other-auth'],
        ]);
        config(['mcp-archive.refresh_profiles' => [
            ['connection_id' => $connection->id, 'target' => 'current', 'tool' => 'get_campaign_report'],
            ['connection_id' => $other->id, 'target' => 'other', 'tool' => 'get_flow_report'],
        ]]);

        $this->actingAs($operator)->get(route('mcp-quick-reports.index'))->assertOk()
            ->assertSee(route('mcp-quick-reports.index', 'briefing'))
            ->assertSee(route('mcp-quick-reports.index', 'package-evidence'))
            ->assertSee(route('mcp-quick-reports.index', 'archive-refresh'))
            ->assertDontSee('Store case to review');
        $this->get(route('mcp-quick-reports.index', 'briefing'))->assertOk()
            ->assertSeeText('Store case to review')->assertDontSee('Foreign case to review');
        $this->get(route('mcp-quick-reports.index', 'package-evidence'))->assertOk()
            ->assertSeeText('#3210')->assertSeeText('Declared weight missing');
        $this->get(route('mcp-quick-reports.index', 'archive-refresh'))->assertOk()
            ->assertSeeText('Get campaign report')->assertDontSee('get_flow_report');
        Http::assertNothingSent();
    }

    public function test_recent_orders_show_the_latest_local_status_only_for_the_active_store(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        Http::preventStrayRequests();
        OrderObservation::factory()->for($store)->create([
            'observed_at' => now()->subDay(), 'summary' => ['financial_status' => 'superseded-status'],
        ]);
        OrderObservation::factory()->for($store)->create(['summary' => ['financial_status' => 'paid']]);
        OrderObservation::factory()->create(['order_number' => '9999']);
        $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'recent-orders'))
            ->assertOk()->assertSeeText('#1001')->assertSeeText('paid')
            ->assertDontSee('superseded-status')->assertDontSee('#9999');
        Http::assertNothingSent();
    }

    public function test_weekly_comparison_uses_completed_store_days_and_reports_missing_coverage(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_timezone' => 'Europe/Sofia']);
        $this->travelTo('2026-10-28 22:30:00 UTC');
        Http::preventStrayRequests();
        $day = Carbon::parse('2026-10-28 12:00:00', $store->shopTimezone());
        WarehouseReceipt::factory()->for($store)->create(['created_at' => $day]);
        app(LocalOperationsRollups::class)->refresh($store, $day);
        app(LocalOperationsRollups::class)->refresh($store, today($store->shopTimezone()));

        $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'weekly-trends'))
            ->assertOk()->assertSeeText('2026-10-22 – 2026-10-28')->assertSeeText('2026-10-15 – 2026-10-21')
            ->assertSeeText('1 / 7')->assertSeeText('0 / 7')
            ->assertViewHas('result', fn (array $result): bool => $result['current']['totals']['receipts'] === 1
                && $result['previous']['materialized_days'] === 0);
        Http::assertNothingSent();
    }

    public function test_quick_reports_require_an_operator_and_reject_unlisted_tools(): void
    {
        $url = route('mcp-quick-reports.index', 'briefing');
        $this->get($url)->assertRedirect(route('login'));

        [$viewer] = $this->userWithStore();
        $this->actingAs($viewer)->get($url)->assertForbidden();

        [$operator] = $this->userWithStore(true);
        $this->actingAs($operator)->get(route('mcp-quick-reports.index', 'update-issue-tool'))->assertNotFound();
    }
}
