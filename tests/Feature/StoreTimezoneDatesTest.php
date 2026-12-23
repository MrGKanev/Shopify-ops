<?php

namespace Tests\Feature;

use App\Models\CarrierClaim;
use App\Models\OperationalIssue;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class StoreTimezoneDatesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_shop_today_follows_the_shop_timezone_and_falls_back_to_utc(): void
    {
        $this->travelTo('2026-12-23 03:00:00');
        [, $losAngeles] = $this->userWithStore(attributes: ['shopify_timezone' => 'America/Los_Angeles']);
        [, $sofia] = $this->userWithStore(attributes: ['shopify_timezone' => 'Europe/Sofia']);
        [, $unknown] = $this->userWithStore(attributes: ['shopify_timezone' => 'Mars/Olympus']);

        $this->assertSame('2026-12-22 00:00:00 America/Los_Angeles', $losAngeles->shopToday()->format('Y-m-d H:i:s e'));
        $this->assertSame('2026-12-23 00:00:00 Europe/Sofia', $sofia->shopToday()->format('Y-m-d H:i:s e'));
        $this->assertSame('2026-12-23 00:00:00 UTC', $unknown->shopToday()->format('Y-m-d H:i:s e'));
    }

    public function test_dashboard_counts_days_in_a_shop_timezone_behind_utc(): void
    {
        $this->travelTo('2026-12-23 03:00:00');
        [$operator, $store] = $this->userWithStore(true, ['shopify_timezone' => 'America/Los_Angeles']);
        $store->auditSnapshots()->create(['tool' => 'run_audit', 'report_date' => '2026-12-22', 'start_date' => '2026-12-01', 'end_date' => '2026-12-22', 'rows_found' => 5, 'result' => ['missing' => []]]);
        $store->pushLogs()->create(['order_number' => '#1001', 'shopify_id' => '1', 'pushed_at' => '2026-12-22 09:00:00']);
        $store->pushLogs()->create(['order_number' => '#1002', 'shopify_id' => '2', 'pushed_at' => '2026-12-22 07:00:00']);
        OperationalIssue::factory()->for($store)->create(['due_date' => '2026-12-22']);
        OperationalIssue::factory()->for($store)->create(['due_date' => '2026-12-21']);
        $store->ignoredOrders()->create(['order_number' => '2001', 'reason' => 'stale', 'ignored_at' => '2026-11-22']);
        $store->ignoredOrders()->create(['order_number' => '2002', 'reason' => 'fresh', 'ignored_at' => '2026-11-23']);

        $response = $this->actingAs($operator)->get(route('dashboard'));

        $response->assertOk()
            ->assertViewHas('pushesToday', 1)
            ->assertViewHas('overdueIssueCount', 1)
            ->assertViewHas('staleIgnoredCount', 1)
            ->assertViewHas('auditsLast30Days', 1);
        $chart = $response->viewData('sevenDayChart');
        $this->assertSame(['date' => '2026-12-22', 'missing' => 5], $chart->last());
        $this->assertSame('2026-12-16', $chart->first()['date']);
    }

    public function test_dashboard_counts_days_in_a_shop_timezone_ahead_of_utc(): void
    {
        $this->travelTo('2026-12-22 23:30:00');
        [$operator, $store] = $this->userWithStore(true, ['shopify_timezone' => 'Europe/Sofia']);
        $store->auditSnapshots()->create(['tool' => 'run_audit', 'report_date' => '2026-12-23', 'start_date' => '2026-12-01', 'end_date' => '2026-12-23', 'rows_found' => 3, 'result' => ['missing' => []]]);
        $store->pushLogs()->create(['order_number' => '#1001', 'shopify_id' => '1', 'pushed_at' => '2026-12-22 22:30:00']);
        $store->pushLogs()->create(['order_number' => '#1002', 'shopify_id' => '2', 'pushed_at' => '2026-12-22 21:30:00']);
        OperationalIssue::factory()->for($store)->create(['due_date' => '2026-12-22']);

        $response = $this->actingAs($operator)->get(route('dashboard'));

        $response->assertOk()
            ->assertViewHas('pushesToday', 1)
            ->assertViewHas('overdueIssueCount', 1);
        $this->assertSame(['date' => '2026-12-23', 'missing' => 3], $response->viewData('sevenDayChart')->last());
    }

    public function test_ignoring_an_order_records_the_shop_date(): void
    {
        $this->travelTo('2026-12-22 23:30:00');
        [$operator, $store] = $this->userWithStore(true, ['shopify_timezone' => 'Europe/Sofia']);

        $this->actingAs($operator)->post(route('ignored-orders.store'), ['order_number' => '#1001', 'reason' => 'Duplicate'])->assertRedirect();
        $this->actingAs($operator)->post(route('ignored-orders.bulk-store'), ['order_numbers' => ['1002']])->assertRedirect();

        $this->assertSame(['2026-12-23', '2026-12-23'], $store->ignoredOrders()->orderBy('order_number')->get()->map(fn ($order): string => $order->ignored_at->toDateString())->all());
    }

    public function test_overdue_filters_use_the_shop_date(): void
    {
        $this->travelTo('2026-12-23 03:00:00');
        [$operator, $store] = $this->userWithStore(true, ['shopify_timezone' => 'America/Los_Angeles']);
        CarrierClaim::factory()->for($store)->create(['external_reference' => 'CLM-DUE-TODAY', 'follow_up_on' => '2026-12-22']);
        CarrierClaim::factory()->for($store)->create(['external_reference' => 'CLM-LATE', 'follow_up_on' => '2026-12-21']);
        OperationalIssue::factory()->for($store)->create(['title' => 'Issue due today', 'due_date' => '2026-12-22']);
        OperationalIssue::factory()->for($store)->create(['title' => 'Issue past due', 'due_date' => '2026-12-21']);

        $this->actingAs($operator)->get(route('carrier-claims.index', ['overdue' => 1]))
            ->assertOk()->assertSee('CLM-LATE')->assertDontSee('CLM-DUE-TODAY');
        $this->actingAs($operator)->get(route('operational-issues.index', ['overdue' => 1]))
            ->assertOk()->assertSeeText('Issue past due')->assertDontSeeText('Issue due today');
    }

    public function test_packaging_report_defaults_to_the_shop_date(): void
    {
        $this->travelTo('2026-12-23 03:00:00');
        [$operator] = $this->userWithStore(true, ['shopify_timezone' => 'America/Los_Angeles']);

        $this->actingAs($operator)->get(route('packaging.report'))
            ->assertOk()
            ->assertViewHas('filters', fn (array $filters): bool => $filters['from'] === '2026-11-23' && $filters['to'] === '2026-12-22');
    }
}
