<?php

namespace Tests\Feature;

use App\Application\Reports\RecordShipmentWeightDeclaration;
use App\Models\PackageMeasurement;
use App\Models\PackagingEntry;
use App\Models\PackagingMaterial;
use App\Models\PackingSession;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PackagingMaterialTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @param array<string, mixed> $overrides */
    private function record(User $user, PackagingMaterial $material, string $type, int $quantity, array $overrides = []): TestResponse
    {
        return $this->actingAs($user)->post(route('packaging.entries.store', $material->id), $overrides + [
            'type' => $type, 'quantity' => $quantity, 'location' => 'Main', 'occurred_on' => today()->toDateString(),
            'note' => 'note', 'confirmed' => '1', 'submission_key' => (string) Str::uuid(),
        ]);
    }

    private function reverse(User $user, PackagingMaterial $material, PackagingEntry $entry): TestResponse
    {
        return $this->actingAs($user)->post(route('packaging.entries.reverse', [$material->id, $entry->id]), ['reason' => 'typo']);
    }

    /** @return array{0: User, 1: PackagingMaterial, 2: Store} */
    private function operatorWithMaterial(): array
    {
        [$operator, $store] = $this->userWithStore(true);

        return [$operator, PackagingMaterial::factory()->for($store)->create(['name' => 'Mailer', 'name_key' => 'mailer']), $store];
    }

    private function balance(PackagingMaterial $material): int
    {
        return (int) $material->entries()->sum('quantity');
    }

    public function test_packaging_forms_reject_invalid_types_ranges_and_report_dates(): void
    {
        [$operator, $material, $store] = $this->operatorWithMaterial();
        $this->actingAs($operator);

        $this->post(route('packaging.store'), ['name' => ['Box'], 'unit' => '', 'low_stock_threshold' => -1])
            ->assertSessionHasErrors(['name', 'unit', 'low_stock_threshold']);
        $this->put(route('packaging.levels.update', $material->id), ['location' => ['Main'], 'low_stock_threshold' => 3, 'reorder_target' => 3])
            ->assertSessionHasErrors(['location', 'reorder_target']);
        $this->post(route('packaging.entries.store', $material->id), [
            'type' => ['receipt'], 'location' => 'Main', 'quantity' => 0,
            'occurred_on' => 'not-a-date', 'confirmed' => '0', 'submission_key' => 'not-a-uuid',
        ])->assertSessionHasErrors(['type', 'quantity', 'occurred_on', 'confirmed', 'submission_key']);
        $this->get(route('packaging.report', ['from' => '2026-03-10', 'to' => '2026-03-09']))
            ->assertSessionHasErrors('to');

        $this->assertSame(1, $store->packagingMaterials()->count());
        $this->assertSame(0, $material->entries()->count());
    }

    #[DataProvider('invalidMaterialFields')]
    public function test_invalid_packaging_material_does_not_create_a_record(string $field, mixed $value, string $message): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $input = ['name' => 'Box', 'unit' => 'pcs'];

        $this->actingAs($operator)->post(route('packaging.store'), [...$input, $field => $value])
            ->assertSessionHasErrors([$field => $message]);

        $this->assertSame(0, $store->packagingMaterials()->count());
    }

    /** @return array<string, array{string, mixed, string}> */
    public static function invalidMaterialFields(): array
    {
        return [
            'name required' => ['name', null, 'The name field is required.'],
            'name length' => ['name', str_repeat('a', 121), 'The name field must not be greater than 120 characters.'],
            'unit required' => ['unit', null, 'The unit field is required.'],
            'unit length' => ['unit', str_repeat('a', 25), 'The unit field must not be greater than 24 characters.'],
            'threshold negative' => ['low_stock_threshold', -1, 'The low stock threshold field must be at least 0.'],
            'threshold maximum' => ['low_stock_threshold', 1000001, 'The low stock threshold field must not be greater than 1000000.'],
            'threshold fractional' => ['low_stock_threshold', 1.5, 'The low stock threshold field must be an integer.'],
            'target zero' => ['reorder_target', 0, 'The reorder target field must be at least 1.'],
            'target maximum' => ['reorder_target', 1000001, 'The reorder target field must not be greater than 1000000.'],
            'active type' => ['active', 'yes', 'The active field must be true or false.'],
        ];
    }

    public function test_reorder_target_must_exceed_the_threshold_for_material_and_location(): void
    {
        [$operator, $material, $store] = $this->operatorWithMaterial();
        $thresholds = ['low_stock_threshold' => 10, 'reorder_target' => 10];

        $this->actingAs($operator)->post(route('packaging.store'), ['name' => 'Box', 'unit' => 'pcs', ...$thresholds])
            ->assertSessionHasErrors(['reorder_target' => 'The reorder target field must be greater than 10.']);
        $this->put(route('packaging.levels.update', $material->id), ['location' => 'Main', ...$thresholds])
            ->assertSessionHasErrors(['reorder_target' => 'The reorder target field must be greater than 10.']);

        $this->assertSame(1, $store->packagingMaterials()->count());
        $this->assertDatabaseCount('packaging_location_levels', 0);
    }

    #[TestWith(['receipt', 1000001, 'The quantity field must not be greater than 1000000.'])]
    #[TestWith(['adjustment', -1000001, 'The quantity field must be at least -1000000.'])]
    #[TestWith(['opening', -1, 'The quantity field must be at least 0.'])]
    #[TestWith(['count', -1, 'The quantity field must be at least 0.'])]
    public function test_quantity_outside_the_range_for_the_entry_type_does_not_change_stock(string $type, int $quantity, string $message): void
    {
        [$operator, $material] = $this->operatorWithMaterial();

        $this->record($operator, $material, $type, $quantity, ['note' => 'Warehouse check'])
            ->assertSessionHasErrors(['quantity' => $message]);

        $this->assertSame(0, $material->entries()->count());
    }

    public function test_recipes_estimate_only_current_account_confirmed_single_packages_without_writing_stock(): void
    {
        [$operator, $material, $store] = $this->operatorWithMaterial();
        $this->travelTo('2026-12-10 12:00:00 UTC');
        $this->actingAs($operator)->put(route('packaging.recipes.save', $material->id), [
            'package_type' => ' Box ', 'recipe_quantity' => 3,
        ])->assertSessionHasNoErrors();

        $session = PackingSession::factory()->for($store)->create(['order_number' => '#1001']);
        $record = app(RecordShipmentWeightDeclaration::class);
        foreach ([[1, 'ONE', 1], [2, 'MULTI', 2], [3, 'UNLINKED', 1]] as [$id, $tracking, $packages]) {
            $record->handle($store, '1001', '42', ['shipmentId' => $id, 'trackingNumber' => $tracking, 'packageCount' => $packages]);
            if ($tracking === 'UNLINKED') {
                continue;
            }
            $hash = PackageMeasurement::trackingHash($tracking);
            $measurement = PackageMeasurement::factory()->create([
                'packing_session_id' => $session->id,
                'label_tracking_hash' => $hash, 'package_type' => 'BOX',
            ]);
            DB::table('package_label_links')->insert([
                'declaration_id' => DB::table('shipment_weight_declarations')->where('shipment_id', (string) $id)->value('id'),
                'measurement_id' => $measurement->id, 'label_tracking_hash' => $hash, 'confirmed_at' => now(),
            ]);
        }

        $this->get(route('packaging.report', ['from' => '2026-12-10', 'to' => '2026-12-10']))
            ->assertOk()->assertViewHas('estimates', fn (array $rows): bool => count($rows) === 1 && $rows[0]['packages'] === 1 && $rows[0]['estimated'] === 3);
        $this->assertSame(0, $material->entries()->count());
        $this->put(route('packaging.recipes.save', $material->id), ['package_type' => 'box', 'recipe_quantity' => 0])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('packaging_material_recipes', 0);
    }

    public function test_pages_require_the_run_audits_gate(): void
    {
        $this->get(route('packaging.index'))->assertRedirect(route('login'));
        [$viewer, $store] = $this->userWithStore();
        $material = PackagingMaterial::factory()->for($store)->create();
        $entry = PackagingEntry::factory()->for($material, 'material')->create();

        $this->actingAs($viewer)->get(route('packaging.index'))->assertForbidden();
        $this->actingAs($viewer)->get(route('packaging.show', $material->id))->assertForbidden();
        $this->actingAs($viewer)->get(route('packaging.report'))->assertForbidden();
        $this->actingAs($viewer)->get(route('packaging.report.export'))->assertForbidden();
        $this->actingAs($viewer)->post(route('packaging.store'), ['name' => 'x', 'unit' => 'pcs'])->assertForbidden();
        $this->actingAs($viewer)->put(route('packaging.update', $material->id), ['name' => 'x', 'unit' => 'pcs'])->assertForbidden();
        $this->record($viewer, $material, 'receipt', 5)->assertForbidden();
        $this->reverse($viewer, $material, $entry)->assertForbidden();
        $this->assertSame(1, PackagingEntry::query()->count());
        $this->assertSame(1, PackagingMaterial::query()->count());
    }

    public function test_materials_and_reports_are_isolated_between_stores(): void
    {
        [$operator, $own] = $this->operatorWithMaterial();
        $foreign = PackagingMaterial::factory()->create(['name' => 'Foreign crate']);
        $foreignEntry = PackagingEntry::factory()->for($foreign, 'material')->create(['location' => 'Elsewhere']);

        $this->actingAs($operator)->get(route('packaging.index'))->assertOk()->assertSee('Mailer')->assertDontSee('Foreign crate');
        $this->actingAs($operator)->get(route('packaging.show', $foreign->id))->assertNotFound();
        $this->actingAs($operator)->put(route('packaging.update', $foreign->id), ['name' => 'x', 'unit' => 'pcs'])->assertNotFound();
        $this->record($operator, $foreign, 'receipt', 5)->assertNotFound();
        $this->reverse($operator, $foreign, $foreignEntry)->assertNotFound();
        $this->reverse($operator, $own, $foreignEntry)->assertNotFound();
        $this->actingAs($operator)->get(route('packaging.report', ['material' => $foreign->id]))->assertOk()->assertDontSee('Elsewhere')->assertDontSee('Foreign crate');
        $this->assertStringNotContainsString('Foreign crate', $this->actingAs($operator)->get(route('packaging.report.export'))->streamedContent());
        $this->assertSame(1, $foreign->entries()->count());
    }

    public function test_materials_are_created_and_updated_with_unique_names_per_store(): void
    {
        [$operator, $material, $store] = $this->operatorWithMaterial();
        PackagingMaterial::factory()->create(['name' => 'Insert', 'name_key' => 'insert']);

        $this->actingAs($operator)->post(route('packaging.store'), ['name' => ' MAILER ', 'unit' => 'pcs'])->assertSessionHasErrors('name');
        $this->actingAs($operator)->post(route('packaging.store'), ['name' => 'Box', 'unit' => 'pcs', 'low_stock_threshold' => 10, 'reorder_target' => 5])->assertSessionHasErrors('reorder_target');
        $this->actingAs($operator)->post(route('packaging.store'), ['name' => 'Insert', 'unit' => 'pcs'])->assertSessionHasNoErrors();
        $this->actingAs($operator)->put(route('packaging.update', $material->id), ['name' => 'Mailer', 'unit' => 'bags', 'low_stock_threshold' => 3])->assertSessionHasNoErrors();

        $this->assertSame(2, $store->packagingMaterials()->count());
        $this->assertSame('bags', $material->refresh()->unit);
        $this->assertFalse($material->active);
        $this->record($operator, $material, 'opening', 5)->assertSessionHasErrors('type');
        $this->assertSame(['packaging_material_create', 'packaging_material_update'], Activity::query()->where('log_name', 'operator-actions')->orderBy('id')->pluck('description')->all());
    }

    public function test_a_physical_count_reconciles_to_receipts_usage_and_adjustments(): void
    {
        [$operator, $material] = $this->operatorWithMaterial();

        $this->record($operator, $material, 'opening', 100, ['occurred_on' => '2026-10-01'])->assertSessionHasNoErrors();
        $this->record($operator, $material, 'receipt', 50, ['occurred_on' => '2026-10-05'])->assertSessionHasNoErrors();
        $this->record($operator, $material, 'usage', 30, ['occurred_on' => '2026-10-10'])->assertSessionHasNoErrors();
        $this->record($operator, $material, 'adjustment', -5, ['occurred_on' => '2026-10-11'])->assertSessionHasNoErrors();
        $this->record($operator, $material, 'count', 112, ['occurred_on' => '2026-10-20'])->assertSessionHasNoErrors();

        $this->assertSame(112, $this->balance($material));
        $count = $material->entries()->where('type', 'count')->sole();
        $this->assertSame(-3, $count->quantity);
        $this->assertSame(112, $count->counted_quantity);
        $this->actingAs($operator)->get(route('packaging.show', $material->id))->assertOk()->assertSee('Expected 115, counted 112');

        $csv = $this->actingAs($operator)->get(route('packaging.report.export', ['from' => '2026-10-01', 'to' => '2026-10-28']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Mailer,pcs,Main,2026-10-01,2026-10-28,0,100,50,30,-5,-3,112', $csv);
        $later = $this->actingAs($operator)->get(route('packaging.report.export', ['from' => '2026-10-06', 'to' => '2026-10-15']))->streamedContent();
        $this->assertStringContainsString('Mailer,pcs,Main,2026-10-06,2026-10-15,150,0,0,30,-5,0,115', $later);
        $this->assertSame(5, Activity::query()->where('description', 'packaging_entry_record')->count());
    }

    public function test_ledger_rules_reject_entries_that_would_not_reconcile(): void
    {
        [$operator, $material] = $this->operatorWithMaterial();

        $this->record($operator, $material, 'receipt', 5)->assertSessionHasErrors('type');
        $this->record($operator, $material, 'opening', 10, ['occurred_on' => '2026-10-10'])->assertSessionHasNoErrors();
        $this->record($operator, $material, 'opening', 10)->assertSessionHasErrors('type');
        $this->record($operator, $material, 'receipt', 5, ['occurred_on' => '2026-10-09'])->assertSessionHasErrors('occurred_on');
        $this->record($operator, $material, 'receipt', 5, ['occurred_on' => '2026-10-29'])->assertSessionHasErrors('occurred_on');
        $this->record($operator, $material, 'usage', 11)->assertSessionHasErrors('quantity');
        $this->record($operator, $material, 'usage', -1)->assertSessionHasErrors('quantity');
        $this->record($operator, $material, 'adjustment', 0)->assertSessionHasErrors('quantity');
        $this->record($operator, $material, 'adjustment', 1, ['note' => ''])->assertSessionHasErrors('note');
        $this->record($operator, $material, 'receipt', 5, ['confirmed' => ''])->assertSessionHasErrors('confirmed');
        $this->record($operator, $material, 'usage', 2, ['occurred_on' => '2026-10-20'])->assertSessionHasNoErrors();
        $this->record($operator, $material, 'count', 8, ['occurred_on' => '2026-10-15'])->assertSessionHasErrors('occurred_on');

        $this->assertSame(8, $this->balance($material));
    }

    public function test_a_resubmitted_form_records_the_entry_once(): void
    {
        [$operator, $material] = $this->operatorWithMaterial();
        $key = (string) Str::uuid();

        $this->record($operator, $material, 'opening', 10, ['submission_key' => $key])->assertSessionHasNoErrors();
        $this->record($operator, $material, 'opening', 10, ['submission_key' => $key])->assertSessionHasNoErrors();

        $this->assertSame(1, $material->entries()->count());
        $this->assertSame(1, Activity::query()->where('description', 'packaging_entry_record')->count());
    }

    public function test_locations_keep_separate_balances_and_ignore_capitalisation(): void
    {
        [$operator, $material] = $this->operatorWithMaterial();
        $this->record($operator, $material, 'opening', 10, ['location' => 'Main']);
        $this->record($operator, $material, 'opening', 4, ['location' => 'Annex']);
        $this->record($operator, $material, 'usage', 3, ['location' => '  main ']);
        $this->record($operator, $material, 'usage', 5, ['location' => 'Annex'])->assertSessionHasErrors('quantity');

        $this->assertSame(7, (int) $material->entries()->where('location', 'Main')->sum('quantity'));
        $this->assertSame(4, (int) $material->entries()->where('location', 'Annex')->sum('quantity'));
        $this->actingAs($operator)->get(route('packaging.report', ['location' => 'Annex']))->assertOk()
            ->assertViewHas('rows', fn (array $rows): bool => count($rows) === 1 && $rows[0]['end'] === 4);
    }

    public function test_reversals_correct_entries_without_deleting_them(): void
    {
        [$operator, $material] = $this->operatorWithMaterial();
        $this->record($operator, $material, 'opening', 10);
        $this->record($operator, $material, 'usage', 4);
        $opening = $material->entries()->where('type', 'opening')->sole();
        $usage = $material->entries()->where('type', 'usage')->sole();

        $this->reverse($operator, $material, $opening)->assertSessionHasErrors('reversal');
        $this->record($operator, $material, 'count', 5);
        $this->reverse($operator, $material, $usage)->assertSessionHasErrors('reversal');
        $this->reverse($operator, $material, $material->entries()->where('type', 'count')->sole())->assertSessionHasNoErrors();
        $this->reverse($operator, $material, $usage)->assertSessionHasNoErrors();
        $this->reverse($operator, $material, $usage)->assertSessionHasErrors('reversal');
        $this->reverse($operator, $material, $material->entries()->where('type', 'reversal')->latest('id')->firstOrFail())->assertSessionHasErrors('reversal');

        $this->assertSame(10, $this->balance($material));
        $this->assertSame(5, $material->entries()->count());
        $this->actingAs($operator)->get(route('packaging.report'))
            ->assertViewHas('rows', fn (array $rows): bool => $rows[0]['used'] === 0 && $rows[0]['count_difference'] === 0 && $rows[0]['end'] === 10);
    }

    public function test_a_reversal_cannot_make_stock_negative(): void
    {
        [$operator, $material] = $this->operatorWithMaterial();
        $this->record($operator, $material, 'opening', 0);
        $this->record($operator, $material, 'receipt', 5);
        $this->record($operator, $material, 'usage', 3);

        $this->reverse($operator, $material, $material->entries()->where('type', 'receipt')->sole())->assertSessionHasErrors('reversal');

        $this->assertSame(2, $this->balance($material));
    }

    public function test_low_stock_is_judged_per_location_with_own_levels_over_defaults(): void
    {
        [$operator, $material, $store] = $this->operatorWithMaterial();
        $material->update(['low_stock_threshold' => 10, 'reorder_target' => 50]);
        PackagingMaterial::factory()->for($store)->create(['low_stock_threshold' => 5, 'reorder_target' => 20]);
        PackagingEntry::factory()->for($material, 'material')->create(['location' => 'A', 'quantity' => 6]);
        PackagingEntry::factory()->for($material, 'material')->create(['location' => 'B', 'quantity' => 40]);

        $this->actingAs($operator)->get(route('packaging.index'))->assertOk()
            ->assertSee('Low stock: A')->assertSee('Order 44')->assertDontSee('Low stock: B')->assertSee('Not counted yet')->assertDontSee('Order 20');

        $this->put(route('packaging.levels.update', $material->id), ['location' => 'B', 'low_stock_threshold' => 45, 'reorder_target' => 100])->assertSessionHasNoErrors();

        $this->get(route('packaging.index'))->assertSee('Low stock: B')->assertSee('Order 60');
        $this->get(route('packaging.show', $material->id))->assertOk()->assertSee('Levels by location');

        $this->put(route('packaging.levels.update', $material->id), ['location' => 'B'])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('packaging_location_levels', 0);
    }

    public function test_location_levels_are_gated_store_scoped_and_validated(): void
    {
        [$operator, $material] = $this->operatorWithMaterial();
        PackagingEntry::factory()->for($material, 'material')->create(['location' => 'A']);
        $foreign = PackagingMaterial::factory()->create();
        [$viewer] = $this->userWithStore();
        $input = ['location' => 'A', 'low_stock_threshold' => 5];

        $this->actingAs($viewer)->put(route('packaging.levels.update', $material->id), $input)->assertForbidden();
        $this->actingAs($operator)->put(route('packaging.levels.update', $foreign->id), $input)->assertNotFound();
        $this->put(route('packaging.levels.update', $material->id), ['location' => 'Nowhere'] + $input)->assertSessionHasErrors('location');
        $this->put(route('packaging.levels.update', $material->id), ['reorder_target' => 5] + $input)->assertSessionHasErrors('reorder_target');

        $this->assertDatabaseCount('packaging_location_levels', 0);
    }

    public function test_csv_export_neutralises_formulas(): void
    {
        [$operator, $material] = $this->operatorWithMaterial();
        $material->update(['name' => '=HYPERLINK("x")']);
        PackagingEntry::factory()->for($material, 'material')->create(['location' => '@cmd']);

        $csv = $this->actingAs($operator)->get(route('packaging.report.export'))->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'@cmd", $csv);
    }
}
