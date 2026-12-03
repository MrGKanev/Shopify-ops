<?php

namespace App\Http\Controllers;

use App\Application\Operations\RecordPackagingEntry;
use App\Http\Requests\PackagingEntryRequest;
use App\Http\Requests\PackagingMaterialRequest;
use App\Models\PackagingMaterial;
use App\Models\Store;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        $rows = $store->packagingMaterials()->orderByDesc('active')->orderBy('name')->get()->map(function (PackagingMaterial $material) use ($balances): array {
            $locations = $balances[$material->getKey()] ?? [];
            $total = $locations === [] ? null : array_sum($locations);

            return [
                'material' => $material,
                'locations' => $locations,
                'total' => $total,
                'low' => $total !== null && $material->active && $material->isLow($total),
                'suggestion' => $total === null ? null : $material->reorderSuggestion($total),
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
        $history = [];
        foreach ($model->entries()->with(['user', 'reversal'])->orderBy('id')->get() as $entry) {
            $before = $balances[$entry->location] ?? 0;
            $balances[$entry->location] = $before + $entry->quantity;
            $history[] = ['entry' => $entry, 'expected' => $before, 'balance' => $balances[$entry->location]];
        }
        ksort($balances);

        return view('packaging.show', [
            'material' => $model,
            'history' => array_slice(array_reverse($history), 0, 200),
            'balances' => $balances,
            'locations' => $store->packagingEntries()->distinct()->orderBy('location')->pluck('location'),
            'submissionKey' => (string) Str::uuid(),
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
