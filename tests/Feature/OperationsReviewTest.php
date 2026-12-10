<?php

namespace Tests\Feature;

use App\Application\Operations\RaiseOperationalIssue;
use App\Models\CarrierClaimPayment;
use App\Models\OperationalIssue;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class OperationsReviewTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_results_count_resolution_cycles_and_exact_received_payments_by_currency(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $issue = OperationalIssue::factory()->for($store)->create(['first_seen_at' => now()->subHours(2), 'opened_at' => now()->subHours(2)]);
        app(RaiseOperationalIssue::class)->resolve($issue);
        $this->travel(1)->hour();
        app(RaiseOperationalIssue::class)->update($issue, ['status' => 'open']);
        $this->travel(3)->hours();
        app(RaiseOperationalIssue::class)->resolve($issue->fresh());
        CarrierClaimPayment::factory()->for($store)->create(['amount' => '0.100001', 'currency' => 'USD', 'received_on' => '2026-10-28']);
        CarrierClaimPayment::factory()->for($store)->create(['amount' => '0.200002', 'currency' => 'USD', 'received_on' => '2026-10-28']);
        CarrierClaimPayment::factory()->for($store)->create(['amount' => '5.000000', 'currency' => 'EUR', 'received_on' => '2026-10-28']);
        CarrierClaimPayment::factory()->for($store)->create(['amount' => '100', 'currency' => 'USD', 'received_on' => '2026-10-27']);
        CarrierClaimPayment::factory()->create(['amount' => '999', 'currency' => 'USD', 'received_on' => '2026-10-28']);

        $this->actingAs($operator)->get(route('operations.review', ['start_date' => '2026-10-28', 'end_date' => '2026-10-28']))
            ->assertOk()->assertViewHas('resolvedCount', 2)->assertViewHas('resolvedIssues', 1)->assertViewHas('reopenedCount', 1)
            ->assertViewHas('averageHours', 2.5)->assertSeeText('0.300003')->assertSeeText('5.000000')->assertDontSeeText('999.000000');
    }

    public function test_legacy_cases_without_a_recorded_cycle_start_do_not_invent_resolution_times(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $issue = OperationalIssue::factory()->for($store)->create(['opened_at' => null, 'first_seen_at' => now()->subDays(30)]);
        app(RaiseOperationalIssue::class)->resolve($issue);

        $this->actingAs($operator)->get(route('operations.review'))->assertOk()->assertViewHas('resolvedCount', 1)->assertViewHas('averageHours', null);
    }

    public function test_review_rejects_invalid_dates_and_viewer_access(): void
    {
        [$operator] = $this->userWithStore(true);
        $this->actingAs($operator)->get(route('operations.review', ['start_date' => 'bad']))->assertSessionHasErrors('start_date');
        [$viewer] = $this->userWithStore();
        $this->actingAs($viewer)->get(route('operations.review'))->assertForbidden();
    }
}
