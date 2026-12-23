<?php

namespace Tests\Feature\Application\Reports;

use App\Application\Reports\FindBillingDiscrepancies;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class FindBillingDiscrepanciesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_window_is_the_last_seven_days_of_the_shops_calendar(): void
    {
        $store = Store::factory()->create(['shopify_timezone' => 'Pacific/Auckland']);
        $this->travelTo('2026-10-28 12:00:00 UTC');
        foreach (['2026-10-22' => 'OLD', '2026-10-23' => 'FIRST', '2026-10-29' => 'TODAY'] as $date => $reason) {
            $this->adjustment($store, ['posted_at' => $date, 'reason' => $reason]);
        }

        $result = $this->find($store);

        $this->assertSame(['start_date' => '2026-10-23', 'end_date' => '2026-10-29', 'timezone' => 'Pacific/Auckland'], $result['window']);
        $this->assertSame(['TODAY', 'FIRST'], array_column($result['rows'], 'reason'));
    }

    public function test_only_this_stores_entries_for_its_current_account_are_examined(): void
    {
        $store = Store::factory()->create();
        $this->adjustment($store, ['reason' => 'OWN']);
        $this->adjustment(Store::factory()->create(), ['reason' => 'OTHER-STORE']);
        ShippingBillingEntry::factory()->for($store)->create(['type' => 'adjustment_debit', 'posted_at' => '2026-10-27', 'account_fingerprint' => hash('sha256', 'previous-account'), 'reason' => 'OLD-ACCOUNT']);

        $result = $this->find($store);

        $this->assertSame(1, $result['examined']);
        $this->assertSame(['OWN'], array_column($result['rows'], 'reason'));
    }

    public function test_excluded_entries_and_non_billing_types_are_ignored(): void
    {
        $store = Store::factory()->create();
        $this->adjustment($store, ['reason' => 'KEPT', 'type' => 'adjustment_credit']);
        $this->adjustment($store, ['reason' => 'EXCLUDED', 'excluded' => true]);
        $this->adjustment($store, ['reason' => 'REFUND', 'type' => 'label_refund']);

        $this->assertSame(['KEPT'], array_column($this->find($store)['rows'], 'reason'));
    }

    public function test_a_label_charge_without_weight_evidence_is_examined_but_not_listed(): void
    {
        $store = Store::factory()->create();
        $this->adjustment($store, ['type' => 'label_charge', 'reason' => 'PLAIN-LABEL']);

        $result = $this->find($store);

        $this->assertSame(1, $result['examined']);
        $this->assertSame(0, $result['matched']);
        $this->assertSame([], $result['rows']);
    }

    public function test_an_unmatched_adjustment_is_listed_with_unknown_weights_and_a_link_to_its_billing_day(): void
    {
        $store = Store::factory()->create();
        $entry = $this->adjustment($store, ['order_number' => '#1001', 'amount' => '3.250000', 'currency' => 'EUR', 'reason' => 'Weight correction']);

        $row = $this->find($store)['rows'][0];

        $this->assertSame('#1001', $row['order_number']);
        $this->assertSame('adjustment_debit', $row['type']);
        $this->assertSame('EUR', $row['currency']);
        $this->assertSame('2026-10-27', $row['posted_at']);
        $this->assertFalse($row['weight_difference']);
        $this->assertSame([null, null, null, null], [$row['measured_g'], $row['declared_g'], $row['carrier_actual_g'], $row['carrier_billable_g']]);
        $this->assertSame(route('shipping-billing.index', ['entry_id' => $entry->id, 'start_date' => '2026-10-27', 'end_date' => '2026-10-27'], absolute: false), $row['path']);
    }

    public function test_results_are_paged_fifteen_entries_at_a_time(): void
    {
        $store = Store::factory()->create();
        foreach (range(1, 16) as $number) {
            $this->adjustment($store, ['reason' => 'R'.$number]);
        }

        $first = $this->find($store);
        $second = $this->find($store, 2);

        $this->assertSame(15, $first['examined']);
        $this->assertTrue($first['has_more']);
        $this->assertSame(1, $second['examined']);
        $this->assertFalse($second['has_more']);
        $this->assertSame(2, $second['page']);
        $this->assertSame('R1', $second['rows'][0]['reason']);
    }

    public function test_no_billing_is_an_empty_result(): void
    {
        $result = $this->find(Store::factory()->create());

        $this->assertSame(0, $result['examined']);
        $this->assertSame([], $result['rows']);
        $this->assertFalse($result['has_more']);
    }

    /** @param array<string, mixed> $attributes */
    private function adjustment(Store $store, array $attributes = []): ShippingBillingEntry
    {
        return ShippingBillingEntry::factory()->forAccount($store)->create(['type' => 'adjustment_debit', 'posted_at' => '2026-10-27', 'shipment_id' => '', ...$attributes]);
    }

    /** @return array<string, mixed> */
    private function find(Store $store, int $page = 1): array
    {
        return app(FindBillingDiscrepancies::class)->handle($store, $page);
    }
}
