<?php

namespace App\Application\Operations;

use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EstimatePackagingUsage
{
    /** @return list<array{material: string, unit: string, package_type: string, packages: int, estimated: int}> */
    public function handle(Store $store, string $from, string $to, ?int $materialId): array
    {
        $recipes = DB::table('packaging_material_recipes as recipes')
            ->join('packaging_materials as materials', 'materials.id', '=', 'recipes.packaging_material_id')
            ->where('materials.store_id', $store->id)->where('materials.active', true)
            ->when($materialId !== null, fn ($query) => $query->where('materials.id', $materialId))
            ->orderBy('materials.name')->orderBy('recipes.package_type')
            ->get(['materials.name', 'materials.unit', 'recipes.package_type', 'recipes.quantity']);
        if ($recipes->isEmpty()) {
            return [];
        }

        $timezone = $store->shopTimezone();
        $types = DB::table('shipment_weight_declarations as declarations')
            ->join('package_label_links as links', 'links.declaration_id', '=', 'declarations.id')
            ->join('package_measurements as measurements', 'measurements.id', '=', 'links.measurement_id')
            ->join('packing_sessions as sessions', 'sessions.id', '=', 'measurements.packing_session_id')
            ->where('declarations.store_id', $store->id)->where('sessions.store_id', $store->id)
            ->where('declarations.account_fingerprint', ShippingBillingEntry::accountFingerprint($store))
            ->where('declarations.package_count', 1)
            ->whereColumn('links.label_tracking_hash', 'declarations.label_tracking_hash')
            ->whereColumn('measurements.label_tracking_hash', 'declarations.label_tracking_hash')
            ->whereNotExists(function ($query): void {
                $query->from('package_label_links as newer')->selectRaw('1')
                    ->whereColumn('newer.declaration_id', 'links.declaration_id')->whereColumn('newer.id', '>', 'links.id');
            })
            ->whereNotExists(function ($query): void {
                $query->from('shipment_weight_declarations as duplicate')->selectRaw('1')
                    ->whereColumn('duplicate.store_id', 'declarations.store_id')
                    ->whereColumn('duplicate.account_fingerprint', 'declarations.account_fingerprint')
                    ->whereColumn('duplicate.label_tracking_hash', 'declarations.label_tracking_hash')
                    ->whereColumn('duplicate.id', '<>', 'declarations.id');
            })
            ->where('declarations.first_observed_at', '>=', Carbon::parse($from, $timezone)->utc())
            ->where('declarations.first_observed_at', '<', Carbon::parse($to, $timezone)->addDay()->utc())
            ->whereNotNull('measurements.package_type')
            ->select('measurements.package_type', 'sessions.order_number as packing_order', 'declarations.order_number as shipment_order')->cursor()
            ->filter(fn (object $row): bool => ltrim((string) $row->packing_order, '#') === $row->shipment_order)
            ->countBy(fn (object $row): string => Str::lower(trim($row->package_type)))->all();

        return array_values($recipes->map(fn (object $recipe): array => [
            'material' => (string) $recipe->name, 'unit' => (string) $recipe->unit, 'package_type' => (string) $recipe->package_type,
            'packages' => ($types[$recipe->package_type] ?? 0), 'estimated' => ($types[$recipe->package_type] ?? 0) * (int) $recipe->quantity,
        ])->all());
    }
}
