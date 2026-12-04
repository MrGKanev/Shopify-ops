<?php

namespace App\Http\Controllers\Admin;

use App\Application\Reports\ImportReplenishmentItems;
use App\Http\Controllers\Controller;
use App\Http\Requests\InboundStockRequest;
use App\Http\Requests\ReplenishmentImportRequest;
use App\Http\Requests\ReplenishmentItemRequest;
use App\Http\Requests\SupplierRequest;
use App\Models\ReplenishmentItem;
use App\Models\Store;
use App\Models\Supplier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ReplenishmentController extends Controller
{
    public function index(Request $request): View
    {
        $store = $this->resolveStore($request);

        return view('admin.replenishment', [
            'suppliers' => $store->suppliers()->withCount('items')->orderBy('name')->get(),
            'items' => $store->replenishmentItems()->with('supplier')->orderBy('sku')->paginate(50),
            'inbound' => $store->inboundStocks()->whereNull('received_at')->orderBy('expected_on')->orderBy('id')->get(),
        ]);
    }

    public function storeSupplier(SupplierRequest $request): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $data = $request->validated();
        $store->suppliers()->updateOrCreate(['name_key' => Supplier::nameKey($data['name'])], $data);

        return $this->saved($request, $store, 'save_supplier', ['name' => $data['name']], __('Supplier saved.'));
    }

    public function destroySupplier(Request $request, int $supplier): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $model = $store->suppliers()->findOrFail($supplier);
        if ($model->items()->exists()) {
            throw ValidationException::withMessages(['supplier' => __('Remove or reassign this supplier\'s SKUs first.')]);
        }
        $model->delete();

        return $this->saved($request, $store, 'delete_supplier', ['name' => $model->name], __('Supplier removed.'));
    }

    public function storeItem(ReplenishmentItemRequest $request): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $data = $request->validated();
        $store->suppliers()->findOrFail($data['supplier_id']);
        $store->replenishmentItems()->updateOrCreate(['sku_key' => ReplenishmentItem::skuKey($data['sku'])], $data);

        return $this->saved($request, $store, 'save_replenishment_item', ['sku' => $data['sku']], __('SKU settings saved.'));
    }

    public function destroyItem(Request $request, int $item): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $model = $store->replenishmentItems()->findOrFail($item);
        $model->delete();

        return $this->saved($request, $store, 'delete_replenishment_item', ['sku' => $model->sku], __('SKU settings removed.'));
    }

    public function import(ReplenishmentImportRequest $request, ImportReplenishmentItems $import): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $count = $import->handle($store, $request->file('file')->getContent());

        return $this->saved($request, $store, 'import_replenishment_items', ['count' => $count], __('Imported :count SKUs.', ['count' => $count]));
    }

    public function storeInbound(InboundStockRequest $request): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $data = $request->validated();
        $store->inboundStocks()->create($data);

        return $this->saved($request, $store, 'add_inbound_stock', $data, __('Inbound stock added.'));
    }

    public function receiveInbound(Request $request, int $inbound): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $model = $store->inboundStocks()->whereNull('received_at')->findOrFail($inbound);
        $model->update(['received_at' => now()]);

        return $this->saved($request, $store, 'receive_inbound_stock', ['sku' => $model->sku, 'quantity' => $model->quantity], __('Marked as received.'));
    }

    public function destroyInbound(Request $request, int $inbound): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $model = $store->inboundStocks()->whereNull('received_at')->findOrFail($inbound);
        $model->delete();

        return $this->saved($request, $store, 'delete_inbound_stock', ['sku' => $model->sku, 'quantity' => $model->quantity], __('Inbound stock removed.'));
    }

    /** @param  array<string, mixed>  $properties */
    private function saved(Request $request, Store $store, string $action, array $properties, string $status): RedirectResponse
    {
        activity('operator-actions')->causedBy($request->user())->performedOn($store)->withProperties($properties)->log($action);

        return to_route('admin.replenishment.index')->with('status', $status);
    }
}
