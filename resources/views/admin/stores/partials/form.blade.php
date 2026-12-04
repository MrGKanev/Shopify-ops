<div class="grid gap-5 sm:grid-cols-2">
    <div class="flex flex-col gap-2 sm:col-span-2">
        <label class="text-sm font-medium" for="label">{{ __('Store name') }}</label>
        <input class="rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" id="label" name="label" value="{{ old('label', $store?->label) }}" required>
        @error('label') <p class="text-sm text-red-600 dark:text-red-400">{{ __($message) }}</p> @enderror
    </div>

    <div class="flex flex-col gap-2">
        <label class="text-sm font-medium" for="slug">{{ __('Internal slug') }}</label>
        <input class="rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" id="slug" name="slug" value="{{ old('slug', $store?->slug) }}" required>
        @error('slug') <p class="text-sm text-red-600 dark:text-red-400">{{ __($message) }}</p> @enderror
    </div>

    <div class="flex flex-col gap-2">
        <label class="text-sm font-medium" for="shopify_store">{{ __('Shopify store') }}</label>
        <div class="flex rounded-lg border border-slate-300 bg-white dark:border-slate-700 dark:bg-slate-950">
            <input class="min-w-0 grow rounded-l-lg bg-transparent px-3 py-2" id="shopify_store" name="shopify_store" value="{{ old('shopify_store', $store?->shopify_store) }}" required>
            <span class="border-l border-slate-300 px-3 py-2 text-sm text-slate-500 dark:border-slate-700 dark:text-slate-400">.myshopify.com</span>
        </div>
        @error('shopify_store') <p class="text-sm text-red-600 dark:text-red-400">{{ __($message) }}</p> @enderror
    </div>

    <div class="flex flex-col gap-2 sm:col-span-2">
        <label class="text-sm font-medium" for="shopify_access_token">{{ __('Shopify access token') }}</label>
        <input class="rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" id="shopify_access_token" name="shopify_access_token" type="password" autocomplete="new-password">
        @if ($store !== null) <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Leave blank to keep the current token.') }}</p> @endif
        @error('shopify_access_token') <p class="text-sm text-red-600 dark:text-red-400">{{ __($message) }}</p> @enderror
    </div>

    <div class="flex flex-col gap-2">
        <label class="text-sm font-medium" for="shopify_client_id">{{ __('Shopify app client ID') }}</label>
        <input class="rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" id="shopify_client_id" name="shopify_client_id" value="{{ old('shopify_client_id', $store?->shopify_client_id) }}" autocomplete="off">
        @error('shopify_client_id') <p class="text-sm text-red-600 dark:text-red-400">{{ __($message) }}</p> @enderror
    </div>

    <div class="flex flex-col gap-2">
        <label class="text-sm font-medium" for="shopify_client_secret">{{ __('Shopify app client secret') }}</label>
        <input class="rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" id="shopify_client_secret" name="shopify_client_secret" type="password" autocomplete="new-password">
        @error('shopify_client_secret') <p class="text-sm text-red-600 dark:text-red-400">{{ __($message) }}</p> @enderror
    </div>

    <div class="flex flex-col gap-2 sm:col-span-2">
        <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('For apps made in the Dev Dashboard, for stores in your own organization. When set, they are used instead of the access token and a new token is requested automatically.') }}</p>
        @if ($store?->usesShopifyClientCredentials())<label class="flex items-center gap-2 text-sm"><input type="checkbox" name="forget_shopify_client_credentials" value="1">{{ __('Remove client credentials') }}</label>@endif
        @error('forget_shopify_client_credentials') <p class="text-sm text-red-600 dark:text-red-400">{{ __('Add an access token before removing the client credentials.') }}</p> @enderror
    </div>

    <div class="flex flex-col gap-2 sm:col-span-2">
        <label class="text-sm font-medium" for="shopify_webhook_secret">{{ __('Shopify webhook signing secret') }}</label>
        <input class="rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" id="shopify_webhook_secret" name="shopify_webhook_secret" type="password" autocomplete="new-password">
        <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Used only to verify incoming webhook signatures. Leave blank to keep the current secret.') }}</p>
        @error('shopify_webhook_secret') <p class="text-sm text-red-600 dark:text-red-400">{{ __($message) }}</p> @enderror
    </div>

    <div class="flex flex-col gap-2">
        <label class="text-sm font-medium" for="shipstation_api_key">{{ __('ShipStation API key') }}</label>
        <input class="rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" id="shipstation_api_key" name="shipstation_api_key" type="password" autocomplete="new-password">
        @if ($store !== null) <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Leave blank to keep the current key.') }}</p> @endif
        @error('shipstation_api_key') <p class="text-sm text-red-600 dark:text-red-400">{{ __($message) }}</p> @enderror
    </div>

    <div class="flex flex-col gap-2">
        <label class="text-sm font-medium" for="shipstation_api_secret">{{ __('ShipStation API secret') }}</label>
        <input class="rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" id="shipstation_api_secret" name="shipstation_api_secret" type="password" autocomplete="new-password">
        @if ($store !== null) <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Leave blank to keep the current secret.') }}</p> @endif
        @error('shipstation_api_secret') <p class="text-sm text-red-600 dark:text-red-400">{{ __($message) }}</p> @enderror
    </div>

    <div class="flex flex-col gap-2 sm:col-span-2">
        <label class="text-sm font-medium" for="shipstation_v2_api_key">{{ __('ShipStation V2 tracking API key') }}</label>
        <input class="rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" id="shipstation_v2_api_key" name="shipstation_v2_api_key" type="password" autocomplete="new-password">
        <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Optional separate V2 key for manual movement checks. Requires tracking API access. Leave blank to keep the key. Checks may count against your API plan.') }}</p>
        @if ($store !== null)<label class="flex items-center gap-2 text-sm"><input type="checkbox" name="forget_shipstation_v2_api_key" value="1">{{ __('Remove V2 tracking key') }}</label>@endif
        @error('shipstation_v2_api_key')<p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
    </div>

    <x-card class="sm:col-span-2">
        <h2 class="text-lg font-semibold">{{ __('Tracking monitoring limits') }}</h2>
        @php
            $movementPolicy = $store?->movementPolicy() ?? (new \App\Models\Store)->movementPolicy();
            $submittedCarriers = old('movement_policy.carriers', $movementPolicy['carriers']);
            $movementCarriers = is_array($submittedCarriers) ? $submittedCarriers : [];
        @endphp
        <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ __('Automatic checks are controlled separately in Report schedules. The UTC daily cap counts manual and automatic tracking attempts, including failed requests. Zero disables all new tracking reads.') }}</p>
        <div class="mt-4 grid gap-4 sm:grid-cols-2">
            @foreach (['lookback_days' => ['Label lookback (days)', 1, 90], 'acceptance_hours' => ['Acceptance grace (hours from label creation)', 1, 720], 'stale_hours' => ['No-progress threshold (hours)', 1, 2160], 'max_labels' => ['Maximum labels per monitoring run', 1, 10], 'daily_limit' => ['Daily tracking-read cap (UTC)', 0, 1000]] as $field => [$label, $min, $max])
                @php($movementValue = old('movement_policy.'.$field, $movementPolicy[$field]))
                <label class="flex flex-col gap-2 text-sm">{{ __($label) }}<input class="rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" name="movement_policy[{{ $field }}]" type="number" min="{{ $min }}" max="{{ $max }}" required value="{{ is_scalar($movementValue) ? $movementValue : $movementPolicy[$field] }}"></label>
            @endforeach
        </div>
        <fieldset class="mt-4 flex flex-wrap gap-3"><legend>{{ __('Verified tracking carriers') }}</legend>
            @foreach (['ups', 'fedex', 'usps', 'stamps_com', 'dhl_express', 'dhl_global_mail', 'ontrac'] as $carrier)
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="movement_policy[carriers][]" value="{{ $carrier }}" @checked(in_array($carrier, $movementCarriers, true))>{{ $carrier }}</label>
            @endforeach
        </fieldset>
        <input type="hidden" name="movement_policy[access_verified]" value="0">
        <label class="mt-4 flex items-center gap-2 text-sm"><input type="checkbox" name="movement_policy[access_verified]" value="1" @checked(old('movement_policy.access_verified', $movementPolicy['access_verified']))>{{ __('I verified tracking access, selected carrier coverage and API costs for this key.') }}</label>
        <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">{{ __('Changing ShipStation credentials or store identity resets this verification. Save the key first, verify it, then confirm here.') }}</p>
    </x-card>

    <div class="flex flex-col gap-2 sm:col-span-2">
        <label class="text-sm font-medium" for="store_number">{{ __('ShipStation store number') }}</label>
        <input class="rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" id="store_number" name="store_number" value="{{ old('store_number', $store?->store_number) }}">
        @error('store_number') <p class="text-sm text-red-600 dark:text-red-400">{{ __($message) }}</p> @enderror
    </div>

    <div class="flex flex-col gap-3 rounded-lg border border-slate-200 p-4 sm:col-span-2 dark:border-slate-800">
        <div class="flex items-center gap-2"><input id="scheduled_audit_enabled" name="scheduled_audit_enabled" type="checkbox" value="1" @checked(old('scheduled_audit_enabled', $store?->scheduled_audit_enabled))><label class="text-sm font-medium" for="scheduled_audit_enabled">{{ __('Run the core audit automatically every day') }}</label></div>
        <div class="flex max-w-xs flex-col gap-2"><label class="text-sm font-medium" for="scheduled_audit_time">{{ __('Local run time') }}</label><input class="rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" id="scheduled_audit_time" name="scheduled_audit_time" type="time" value="{{ old('scheduled_audit_time', $store?->scheduled_audit_time?->format('H:i')) }}"><p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Uses the application timezone and scans the previous 30 days.') }}</p></div>
    </div>

    <x-card class="sm:col-span-2">
        <h2 class="text-lg font-semibold">{{ __('Operational digest defaults') }}</h2>
        <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ __('Used for fresh operational snapshots in the existing daily email digest. Enable Operational Digest in Email Rules.') }}</p>
        <div class="mt-4 grid gap-4 sm:grid-cols-2">
            @foreach (['sla_days' => 'Fulfillment SLA (calendar days)', 'lookback_days' => 'Order lookback (calendar days)'] as $key => $label)
                <label class="flex flex-col gap-2 text-sm font-medium">{{ __($label) }}<input name="operational_digest_policy[{{ $key }}]" type="number" min="1" max="365" required value="{{ old('operational_digest_policy.'.$key, ($store?->operationalDigestPolicy() ?? ['sla_days' => 3, 'lookback_days' => 30])[$key]) }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950">@error('operational_digest_policy.'.$key)<span class="text-sm text-red-600 dark:text-red-400">{{ __($message) }}</span>@enderror</label>
            @endforeach
        </div>
    </x-card>

    <x-card class="sm:col-span-2">
        <h2 class="text-lg font-semibold">{{ __('Return exception deadlines') }}</h2>
        <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ __('Business days are Monday to Friday in the shop timezone. Public holidays are not excluded.') }}</p>
        <div class="mt-4 grid gap-4 sm:grid-cols-3">
            @foreach (['approval_days' => 'Return approval (business days)', 'processing_days' => 'Processing after warehouse receipt (business days)', 'exchange_days' => 'Exchange completion (business days)'] as $key => $label)
                <label class="flex flex-col gap-2 text-sm font-medium" for="return-{{ $key }}">{{ __($label) }}
                    <input id="return-{{ $key }}" name="return_exception_policy[{{ $key }}]" type="number" min="1" max="90" required value="{{ old('return_exception_policy.'.$key, ($store?->returnExceptionPolicy() ?? ['approval_days' => 2, 'processing_days' => 3, 'exchange_days' => 5])[$key]) }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950">
                    @error('return_exception_policy.'.$key)<span class="text-sm text-red-600 dark:text-red-400">{{ __($message) }}</span>@enderror
                </label>
            @endforeach
        </div>
    </x-card>

    <div class="flex flex-col gap-2 sm:col-span-2">
        <label class="text-sm font-medium" for="delivery_watch_days">{{ __('Delivery watch threshold (days)') }}</label>
        <input class="max-w-xs rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" id="delivery_watch_days" name="delivery_watch_days" type="number" min="1" max="90" value="{{ old('delivery_watch_days', $store?->delivery_watch_days ?? 5) }}" required>
        <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Create an issue if no delivery confirmation appears after this many days.') }}</p>
        @error('delivery_watch_days') <p class="text-sm text-red-600 dark:text-red-400">{{ __($message) }}</p> @enderror
    </div>
</div>

<div class="mt-6 flex items-center gap-3">
    <x-button type="submit">{{ __('Save store') }}</x-button>
    <a class="text-sm font-semibold text-slate-600 hover:text-slate-900 dark:text-slate-300 dark:hover:text-white" href="{{ route('admin.stores.index') }}">{{ __('Cancel') }}</a>
</div>
