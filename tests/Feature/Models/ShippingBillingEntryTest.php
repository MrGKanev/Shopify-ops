<?php

namespace Tests\Feature\Models;

use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class ShippingBillingEntryTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_for_store_account_keeps_only_entries_of_the_current_shipstation_account(): void
    {
        $store = Store::factory()->create(['shipstation_api_key' => 'current-key']);
        $current = ShippingBillingEntry::factory()->forAccount($store)->create();
        ShippingBillingEntry::factory()->for($store)->create(['account_fingerprint' => hash('sha256', 'previous-account')]);

        $entries = $store->shippingBillingEntries()->forStoreAccount($store)->pluck('id')->all();

        $this->assertSame([$current->id], $entries);
    }

    public function test_label_charges_exclude_adjustments_and_excluded_charges(): void
    {
        $store = Store::factory()->create();
        $charge = ShippingBillingEntry::factory()->forAccount($store)->create();
        ShippingBillingEntry::factory()->forAccount($store)->create(['excluded' => true]);
        ShippingBillingEntry::factory()->forAccount($store)->create(['type' => 'adjustment_debit']);

        $this->assertSame([$charge->id], ShippingBillingEntry::query()->labelCharges()->pluck('id')->all());
    }

    public function test_posted_between_includes_both_dates(): void
    {
        $store = Store::factory()->create();
        $entries = collect(['2026-09-30', '2026-10-01', '2026-10-07', '2026-10-08'])
            ->map(fn (string $date): int => ShippingBillingEntry::factory()->forAccount($store)->create(['posted_at' => $date])->id);

        $inWindow = ShippingBillingEntry::query()->postedBetween('2026-10-01', '2026-10-07')->orderBy('id')->pluck('id')->all();
        $throughEnd = ShippingBillingEntry::query()->postedThrough('2026-10-07')->orderBy('id')->pluck('id')->all();

        $this->assertSame([$entries[1], $entries[2]], $inWindow);
        $this->assertSame([$entries[0], $entries[1], $entries[2]], $throughEnd);
    }
}
