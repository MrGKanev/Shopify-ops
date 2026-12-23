<?php

namespace App\Http\Controllers;

use App\Application\Operations\RecordPackagingEntry;
use App\Http\Requests\PackagingEntryRequest;
use App\Http\Requests\PackagingLevelRequest;
use App\Http\Requests\PackagingMaterialRequest;
use App\Models\PackagingMaterial;
use App\Models\Store;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PackagingMaterialController extends Controller
{
    public function index(Request $request): View
    {
        $store = $this->resolveStore($request);
        $balances = [];
        $sums = $store->packagingEntries()
            ->selectRaw('packaging_material_id, location, sum(quantity) as balance')
            ->groupBy('packaging_material_id', 'location')->orderBy('location')->get();
        foreach ($sums as $sum) {
            $balances[$sum->packaging_material_id][$sum->location] = (int) $sum->getAttribute('balance');
        }
        $rows = $store->packagingMaterials()->with('locationLevels')->orderByDesc('active')->orderBy('name')->get()->map(function (PackagingMaterial $material) use ($balances): array {
            $locations = $balances[$material->getKey()] ?? [];
            $low = [];
            $suggestions = [];
            foreach ($locations as $location => $balance) {
                $location = (string) $location;
                if ($material->isLow($location, $balance)) {
                    $low[] = $location;
                }
                $suggestion = $material->reorderSuggestion($location, $balance);
                if ($suggestion !== null) {
                    $suggestions[$location] = $suggestion;
                }
            }

            return [
                'material' => $material,
                'locations' => $locations,
                'total' => $locations === [] ? null : array_sum($locations),
                'low' => $low,
                'suggestions' => $suggestions,
            ];
        });

        return view('packaging.index', ['rows' => $rows]);
    }

    public function store(PackagingMaterialRequest $request): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $material = $store->packagingMaterials()->create($this->attributes($request, $store, null));
        $this->log($request, $store, 'packaging_material_create', ['material_id' => $material->getKey(), 'name' => $material->name]);

        return redirect()->route('packaging.show', $material->getKey())->with('status', __('Material saved.'));
    }

    public function show(Request $request, int $material): View
    {
        $store = $this->resolveStore($request);
        $model = $store->packagingMaterials()->findOrFail($material);
        $balances = [];
        foreach ($model->entries()->toBase()->selectRaw('location, sum(quantity) as balance')->groupBy('location')->get() as $sum) {
            $balances[(string) $sum->location] = (int) $sum->balance;
        }
        ksort($balances);
        $running = $balances;
        $history = [];
        foreach ($model->entries()->with(['user', 'reversal'])->orderByDesc('id')->limit(200)->get() as $entry) {
            $balance = $running[$entry->location] ?? 0;
            $running[$entry->location] = $balance - $entry->quantity;
            $history[] = ['entry' => $entry, 'expected' => $running[$entry->location], 'balance' => $balance];
        }

        return view('packaging.show', [
            'material' => $model,
            'history' => $history,
            'balances' => $balances,
            'locations' => $store->packagingEntries()->distinct()->orderBy('location')->pluck('location'),
            'submissionKey' => (string) Str::uuid(),
            'recipes' => DB::table('packaging_material_recipes')->where('packaging_material_id', $model->id)->orderBy('package_type')->get(),
        ]);
    }

    public function update(PackagingMaterialRequest $request, int $material): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $model = $store->packagingMaterials()->findOrFail($material);
        $model->update($this->attributes($request, $store, $model) + ['active' => $request->boolean('active')]);
        $this->log($request, $store, 'packaging_material_update', ['material_id' => $model->getKey(), 'changes' => array_keys($model->getChanges())]);

        return redirect()->route('packaging.show', $model->getKey())->with('status', __('Material saved.'));
    }

    public function saveRecipe(Request $request, int $material): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $model = $store->packagingMaterials()->findOrFail($material);
        $input = $request->validate([
            'package_type' => ['required', 'string', 'max:80'],
            'recipe_quantity' => ['required', 'integer', 'between:0,1000000'],
        ]);
        $packageType = Str::lower(trim($input['package_type']));
        $identity = ['packaging_material_id' => $model->id, 'package_type' => $packageType];
        if ((int) $input['recipe_quantity'] === 0) {
            DB::table('packaging_material_recipes')->where($identity)->delete();
        } else {
            DB::table('packaging_material_recipes')->upsert(
                [$identity + ['quantity' => (int) $input['recipe_quantity']]], array_keys($identity), ['quantity'],
            );
        }

        return redirect()->route('packaging.show', $model->id)->with('status', __('Packaging recipe saved.'));
    }

    public function updateLevel(PackagingLevelRequest $request, int $material): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $model = $store->packagingMaterials()->findOrFail($material);
        $location = $request->string('location')->toString();
        if (! $model->entries()->where('location', $location)->exists()) {
            throw ValidationException::withMessages(['location' => __('Record an opening count for this location first.')]);
        }
        $levels = ['low_stock_threshold' => $request->validated('low_stock_threshold'), 'reorder_target' => $request->validated('reorder_target')];
        if ($levels['low_stock_threshold'] === null && $levels['reorder_target'] === null) {
            $model->locationLevels()->where('location', $location)->delete();
        } else {
            $model->locationLevels()->updateOrCreate(['location' => $location], $levels);
        }
        $this->log($request, $store, 'packaging_level_update', ['material_id' => $model->getKey(), 'location' => $location, ...$levels]);

        return redirect()->route('packaging.show', $model->getKey())->with('status', __('Location levels saved.'));
    }

    public function storeEntry(PackagingEntryRequest $request, int $material, RecordPackagingEntry $record): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $model = $store->packagingMaterials()->findOrFail($material);
        $entry = $record->handle($model, [
            'type' => $request->string('type')->toString(),
            'location' => $request->string('location')->toString(),
            'quantity' => $request->integer('quantity'),
            'occurred_on' => $request->string('occurred_on')->toString(),
            'note' => $request->validated('note'),
            'submission_key' => $request->string('submission_key')->toString(),
        ], $this->authenticatedUser($request));
        if ($entry->wasRecentlyCreated) {
            $this->log($request, $store, 'packaging_entry_record', ['material_id' => $model->getKey(), 'entry_id' => $entry->getKey(), 'type' => $entry->type, 'location' => $entry->location, 'quantity' => $entry->quantity]);
        }

        return redirect()->route('packaging.show', $model->getKey())->with('status', __('Stock entry recorded.'));
    }

    public function reverseEntry(Request $request, int $material, int $entry, RecordPackagingEntry $record): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $model = $store->packagingMaterials()->findOrFail($material);
        $original = $model->entries()->findOrFail($entry);
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:255']])['reason'];
        $reversal = $record->reverse($model, $original, $reason, $this->authenticatedUser($request));
        $this->log($request, $store, 'packaging_entry_reverse', ['material_id' => $model->getKey(), 'entry_id' => $original->getKey(), 'reversal_id' => $reversal->getKey()]);

        return redirect()->route('packaging.show', $model->getKey())->with('status', __('Entry reversed.'));
    }

    /** @return array<string, mixed> */
    private function attributes(PackagingMaterialRequest $request, Store $store, ?PackagingMaterial $material): array
    {
        $attributes = $request->safe()->only(['name', 'unit', 'low_stock_threshold', 'reorder_target']);
        $attributes['name_key'] = PackagingMaterial::nameKey((string) $attributes['name']);
        $duplicate = $store->packagingMaterials()->where('name_key', $attributes['name_key'])
            ->when($material !== null, fn ($query) => $query->whereKeyNot($material?->getKey()))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['name' => __('This store already has a material with that name.')]);
        }

        return $attributes;
    }

    /** @param array<string, mixed> $properties */
    private function log(Request $request, Store $store, string $action, array $properties): void
    {
        activity('operator-actions')->causedBy($request->user())->performedOn($store)->withProperties($properties)->log($action);
    }
}
