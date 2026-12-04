<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreStoreRequest;
use App\Http\Requests\StoreUpdateRequest;
use App\Models\Store;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class StoreController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(): View
    {
        $stores = Store::query()
            ->select(['id', 'slug', 'label', 'shopify_store'])
            ->withCount('users')
            ->orderBy('label')
            ->orderBy('id')
            ->paginate(25);

        return view('admin.stores.index', compact('stores'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(): View
    {
        return view('admin.stores.create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreStoreRequest $request): RedirectResponse
    {
        $store = DB::transaction(function () use ($request): Store {
            $store = Store::create($request->validated());
            $this->authenticatedUser($request)->stores()->attach($store);

            return $store;
        });

        return redirect()
            ->route('admin.stores.edit', $store)
            ->with('status', __('Store created.'));
    }

    /**
     * Display the specified resource.
     */
    public function edit(Store $store): View
    {
        $store->loadCount(['shipStationEvents as shipstation_failed_events_count' => fn ($query) => $query->where('status', 'failed')]);

        return view('admin.stores.edit', compact('store'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(StoreUpdateRequest $request, Store $store): RedirectResponse
    {
        $attributes = $request->safe()->except([
            'shopify_access_token',
            'shopify_client_id',
            'shopify_client_secret',
            'forget_shopify_client_credentials',
            'shopify_webhook_secret',
            'shipstation_api_key',
            'shipstation_api_secret',
            'shipstation_v2_api_key',
            'forget_shipstation_v2_api_key',
        ]);

        foreach (['shopify_access_token', 'shopify_client_id', 'shopify_client_secret', 'shopify_webhook_secret', 'shipstation_api_key', 'shipstation_api_secret', 'shipstation_v2_api_key'] as $credential) {
            if ($request->filled($credential)) {
                $attributes[$credential] = $request->validated($credential);
            }
        }

        if ($request->boolean('forget_shipstation_v2_api_key')) {
            $attributes['shipstation_v2_api_key'] = null;
        }

        if ($request->boolean('forget_shopify_client_credentials')) {
            $attributes['shopify_client_id'] = null;
            $attributes['shopify_client_secret'] = null;
        }

        Cache::lock('shipstation-monitoring:'.$store->id, 300)->block(5, function () use ($store, $attributes): void {
            $store->refresh();
            if ($store->shipstation_monitoring_enabled || ! empty($store->shipstation_monitoring_subscriptions) || $store->shipstation_monitoring_token !== null) {
                foreach (['shipstation_api_key', 'shipstation_api_secret', 'store_number', 'shopify_store', 'slug'] as $field) {
                    if (array_key_exists($field, $attributes) && (string) $attributes[$field] !== (string) $store->{$field}) {
                        throw ValidationException::withMessages([$field => __('Disable ShipStation monitoring and remove its subscriptions before changing the integration identity.')]);
                    }
                }
            }
            $store->update($attributes);
        });

        $rotatedCredentials = array_values(array_filter(['shopify_access_token', 'shopify_client_secret', 'shopify_webhook_secret', 'shipstation_api_key', 'shipstation_api_secret', 'shipstation_v2_api_key'], fn (string $credential): bool => $request->filled($credential) && ($credential !== 'shipstation_v2_api_key' || ! $request->boolean('forget_shipstation_v2_api_key'))));
        if ($request->boolean('forget_shipstation_v2_api_key')) {
            activity('administration')->causedBy($request->user())->performedOn($store)->event('credentials_removed')->withProperties(['credential_fields' => ['shipstation_v2_api_key']])->log('V2 tracking key removed');
        }
        if ($request->boolean('forget_shopify_client_credentials')) {
            activity('administration')->causedBy($request->user())->performedOn($store)->event('credentials_removed')->withProperties(['credential_fields' => ['shopify_client_id', 'shopify_client_secret']])->log('Shopify client credentials removed');
        }
        if ($rotatedCredentials !== []) {
            activity('administration')->causedBy($request->user())->performedOn($store)->event('credentials_rotated')->withProperties(['store_id' => $store->getKey(), 'credential_fields' => $rotatedCredentials])->log('Store credentials rotated');
        }

        return back()->with('status', __('Store updated.'));
    }
}
