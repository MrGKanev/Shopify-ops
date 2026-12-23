<?php

namespace Tests\Feature;

use App\Models\CarrierClaim;
use App\Models\CarrierClaimPayment;
use App\Models\IssueEntry;
use App\Models\OperationalIssue;
use App\Models\PackagingEntry;
use App\Models\PackagingMaterial;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Busy screens keep a fixed query budget however many rows the store has, so N+1 regressions fail here first. Budgets include the cold-cache health-incident lookup. */
class PageQueryBudgetTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $user;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->user, $this->store] = $this->userWithStore(operator: true);
    }

    public function test_dashboard_stays_within_its_query_budget(): void
    {
        foreach (range(0, 29) as $daysAgo) {
            $date = now()->subDays($daysAgo)->toDateString();
            $this->store->auditSnapshots()->create(['tool' => 'run_audit', 'report_date' => $date, 'start_date' => $date, 'end_date' => $date, 'rows_found' => 1, 'result' => ['missing' => [['name' => '#'.(1000 + $daysAgo % 3)]]]]);
        }
        foreach (range(1, 25) as $number) {
            $this->store->ignoredOrders()->create(['order_number' => (string) (5000 + $number), 'reason' => 'Test', 'ignored_at' => now()->subDays($number * 2)->toDateString()]);
        }
        OperationalIssue::factory()->count(25)->create(['store_id' => $this->store->id]);

        $this->assertQueryBudget(route('dashboard'), 9);
    }

    public function test_operations_review_stays_within_its_query_budget(): void
    {
        OperationalIssue::factory()->count(10)->create(['store_id' => $this->store->id]);
        IssueEntry::factory()->count(40)->create(['store_id' => $this->store->id]);
        CarrierClaimPayment::factory()->count(5)->for(CarrierClaim::factory()->create(['store_id' => $this->store->id]), 'claim')->create();

        $this->assertQueryBudget(route('operations.review'), 17);
    }

    public function test_packaging_material_history_reads_only_the_shown_entries(): void
    {
        $material = PackagingMaterial::factory()->create(['store_id' => $this->store->id]);
        PackagingEntry::factory()->count(210)->create(['packaging_material_id' => $material->id, 'quantity' => 1]);
        PackagingEntry::factory()->create(['packaging_material_id' => $material->id, 'location' => 'Shop', 'quantity' => 7]);

        $response = $this->assertQueryBudget(route('packaging.show', $material), 10);

        $this->assertSame(['Shop' => 7, 'Warehouse' => 210], $response->viewData('balances'));
        $history = $response->viewData('history');
        $this->assertCount(200, $history);
        $this->assertSame(['expected' => 0, 'balance' => 7], array_intersect_key($history[0], ['expected' => 0, 'balance' => 0]));
        $this->assertSame(['expected' => 209, 'balance' => 210], array_intersect_key($history[1], ['expected' => 0, 'balance' => 0]));
        $this->assertSame(['expected' => 11, 'balance' => 12], array_intersect_key($history[199], ['expected' => 0, 'balance' => 0]));
    }

    private function assertQueryBudget(string $url, int $budget): TestResponse
    {
        $this->actingAs($this->user);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->get($url);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $response->assertOk();
        $this->assertLessThanOrEqual($budget, $queries, "{$url} ran {$queries} queries; the budget is {$budget}.");

        return $response;
    }
}
