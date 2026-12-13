<?php

namespace App\Http\Controllers;

use App\Http\Requests\RecordWarehouseReceiptRequest;
use App\Models\WarehouseReceipt;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ReturnReceiptController extends Controller
{
    public function index(Request $request): View
    {
        $store = $this->resolveStore($request);
        $filter = $request->validate([
            'return_gid' => ['nullable', 'string', 'regex:~\Agid://shopify/Return/[0-9]{1,32}\z~'],
            'fulfillment_line_gid' => ['nullable', 'string', 'regex:~\Agid://shopify/FulfillmentLineItem/[0-9]{1,32}\z~'],
            'context_store' => ['nullable', 'integer'],
            'order_number' => ['nullable', 'string', 'max:100'],
            'sku' => ['nullable', 'string', 'max:255'],
            'location_name' => ['nullable', 'string', 'max:255'],
            'location_gid' => ['nullable', 'string', 'regex:~\Agid://shopify/Location/[0-9]{1,32}\z~'],
        ]);

        $context = [];
        if ((int) ($filter['context_store'] ?? 0) === $store->id && $request->hasValidSignatureWhileIgnoring(['page'])) {
            $context = array_intersect_key($filter, array_flip(['order_number', 'sku', 'location_name']));
        }

        return view('reports.warehouse-receipts', [
            'context' => $context,
            'filter' => $filter,
            'receipts' => WarehouseReceipt::query()->where('store_id', $store->id)
                ->when(isset($filter['return_gid']), fn ($query) => $query->where('return_gid', $filter['return_gid']))
                ->withExists('reversal')->latest('id')->paginate(30)->withQueryString(),
        ]);
    }

    public function store(RecordWarehouseReceiptRequest $request): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $input = $request->validated();
        $input['quantity'] = (int) $input['quantity'];
        $input['reference'] = strtolower($input['reference']);
        $receipt = WarehouseReceipt::query()->firstOrCreate(
            ['store_id' => $store->id, 'reference' => $input['reference']],
            [...$input, 'user_id' => $this->authenticatedUser($request)->id],
        );
        if ($receipt->reverses_id !== null || $receipt->only(array_keys($input)) !== $input) {
            throw ValidationException::withMessages(['reference' => __('This receipt reference was already used with different details.')]);
        }

        return redirect()->route('warehouse-receipts.index', ['return_gid' => $receipt->return_gid])->with('status', __('Warehouse receipt recorded.'));
    }

    public function reverse(Request $request, int $receipt): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $user = $this->authenticatedUser($request);
        $posted = DB::transaction(function () use ($store, $receipt, $user): WarehouseReceipt {
            $original = WarehouseReceipt::query()->where('store_id', $store->id)->whereNull('reverses_id')->lockForUpdate()->findOrFail($receipt);

            return WarehouseReceipt::query()->firstOrCreate(['reverses_id' => $original->id], [
                ...$original->only(['store_id', 'return_gid', 'fulfillment_line_gid', 'location_gid', 'quantity']),
                'reference' => ':reversal:'.$original->id,
                'user_id' => $user->id,
            ]);
        }, 3);

        return redirect()->route('warehouse-receipts.index', ['return_gid' => $posted->return_gid])->with('status', __('Warehouse receipt reversed.'));
    }
}
