@extends('layouts.app')

@section('content')
    <div class="flex flex-col gap-6">
        <section class="flex flex-col gap-2">
            <p class="text-sm font-medium text-amber-600 dark:text-amber-400">{{ __('Write actions — changes ShipStation and Shopify') }}</p>
            <h1 class="text-3xl font-bold">{{ __('Push order / fix note') }}</h1>
            <p class="text-slate-500 dark:text-slate-400">{{ __('Manually create a Shopify order in ShipStation when the automatic sync missed it, or correct an order\'s Shopify note.') }}</p>
        </section>

        @if (session('status'))
            <x-alert tone="ok">{{ session('status') }}</x-alert>
        @endif

        @if (isset($customsResult))
            <x-report.customs-readiness :result="$customsResult" />
        @endif

        <section class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
            <h2 class="text-xl font-bold">{{ __('Push to ShipStation') }}</h2>
            <p class="text-sm text-slate-500 dark:text-slate-400">{{ __('Fetches the order from Shopify and creates it in ShipStation as') }} <code>awaiting_shipment</code>{{ __('. This creates a real order — preview the payload first.') }}</p>

            <form class="flex flex-col gap-3 sm:flex-row sm:items-end" method="POST" action="{{ route('orders.push.store') }}" id="push-form" data-confirm="{{ __('Create this order in ShipStation now?') }}">
                @csrf
                <div class="flex grow flex-col gap-2">
                    <label class="text-sm font-medium" for="push_order_number">{{ __('Order number') }}</label>
                    <input class="rounded-lg border border-slate-300 bg-white px-3 py-2 outline-none ring-indigo-500 focus:ring-2 dark:border-slate-700 dark:bg-slate-950" id="push_order_number" name="order_number" value="{{ old('order_number', $customsOrderNumber ?? '') }}" placeholder="#65075" maxlength="64" aria-invalid="{{ $errors->has('order_number') ? 'true' : 'false' }}" @if ($errors->has('order_number')) aria-describedby="push-order-number-error" @endif>
                    @error('order_number')
                        <p class="text-sm text-red-600 dark:text-red-400" id="push-order-number-error" role="alert">{{ __($message) }}</p>
                    @enderror
                </div>
                <x-button variant="ghost" id="push-preview-btn">{{ __('Preview payload') }}</x-button>
                <x-button type="submit" variant="ghost" :formaction="route('orders.customs.check')">{{ __('Check customs') }}</x-button>
                <button class="rounded-lg bg-amber-600 px-5 py-2.5 font-semibold text-white hover:bg-amber-500" type="submit">{{ __('Push to ShipStation') }}</button>
            </form>
            <x-cache-note :minutes="\App\Application\Orders\CheckOrderCustoms::PRODUCTS_CACHE_MINUTES">
                <x-button type="submit" variant="ghost" size="sm" form="push-form" :formaction="route('orders.customs.check')" name="refresh" value="1">{{ __('Check customs with fresh data') }}</x-button>
            </x-cache-note>
            @if (session('addressIssues'))
                <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-amber-800 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200" role="alert">
                    <p class="font-semibold">{{ __('Shipping address problems') }}</p>
                    <ul class="mt-1 list-disc pl-5">
                        @foreach (session('addressIssues') as $issue)
                            <li>{{ __($issue['message']) }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <label class="flex items-center gap-2 text-sm">
                <input type="checkbox" name="confirm_address_issues" value="1" form="push-form" @checked(old('confirm_address_issues'))>
                {{ __('Push even if the shipping address has critical problems') }}
            </label>
            <p id="push-preview-error" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-800 dark:bg-red-950 dark:text-red-200" role="alert" data-fallback="{{ __('The payload preview could not be loaded. Try again or check API health.') }}" hidden></p>
            <pre id="push-preview-output" class="hidden overflow-x-auto rounded-lg bg-slate-50 p-3 text-xs dark:bg-slate-950"></pre>
        </section>

        <script @cspNonce>
            document.getElementById('push-preview-btn')?.addEventListener('click', async () => {
                const form = document.getElementById('push-form');
                const output = document.getElementById('push-preview-output');
                const error = document.getElementById('push-preview-error');
                output.classList.add('hidden');
                error.hidden = true;
                try {
                    const response = await fetch('{{ route('orders.push.preview') }}', {
                        method: 'POST',
                        headers: {'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest'},
                        body: new URLSearchParams(new FormData(form)),
                    });
                    const data = await response.json().catch(() => null);
                    if (!response.ok || data === null) {
                        const validationMessage = data?.errors ? Object.values(data.errors).flat()[0] : null;
                        throw new Error(data?.error ?? validationMessage ?? data?.message ?? error.dataset.fallback);
                    }
                    output.textContent = JSON.stringify(data, null, 2);
                    output.classList.remove('hidden');
                } catch (exception) {
                    error.textContent = exception instanceof Error && exception.message ? exception.message : error.dataset.fallback;
                    error.hidden = false;
                }
            });
        </script>

        <section class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
            <h2 class="text-xl font-bold">{{ __('Save order note') }}</h2>
            <p class="text-sm text-slate-500 dark:text-slate-400">{{ __('Replaces the Shopify order\'s note. Look up the order first to find its numeric order ID.') }}</p>

            <form class="grid gap-3" method="POST" action="{{ route('orders.note.update') }}">
                @csrf
                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="flex flex-col gap-2">
                        <label class="text-sm font-medium" for="note_order_number">{{ __('Order number') }}</label>
                        <input class="rounded-lg border border-slate-300 bg-white px-3 py-2 outline-none ring-indigo-500 focus:ring-2 dark:border-slate-700 dark:bg-slate-950" id="note_order_number" name="order_number" value="{{ old('order_number') }}" placeholder="#65075" maxlength="64" aria-invalid="{{ $errors->has('order_number') ? 'true' : 'false' }}" @if ($errors->has('order_number')) aria-describedby="note-order-number-error" @endif>
                        @error('order_number')
                            <p class="text-sm text-red-600 dark:text-red-400" id="note-order-number-error" role="alert">{{ __($message) }}</p>
                        @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="text-sm font-medium" for="order_id">{{ __('Shopify order ID') }}</label>
                        <input class="rounded-lg border border-slate-300 bg-white px-3 py-2 outline-none ring-indigo-500 focus:ring-2 dark:border-slate-700 dark:bg-slate-950" id="order_id" name="order_id" value="{{ old('order_id') }}" placeholder="65075001" maxlength="20" aria-invalid="{{ $errors->has('order_id') ? 'true' : 'false' }}" @if ($errors->has('order_id')) aria-describedby="order-id-error" @endif>
                        @error('order_id')
                            <p class="text-sm text-red-600 dark:text-red-400" id="order-id-error" role="alert">{{ __($message) }}</p>
                        @enderror
                    </div>
                </div>
                <div class="flex flex-col gap-2">
                    <label class="text-sm font-medium" for="note">{{ __('Note') }}</label>
                    <textarea class="min-h-24 rounded-lg border border-slate-300 bg-white px-3 py-2 outline-none ring-indigo-500 focus:ring-2 dark:border-slate-700 dark:bg-slate-950" id="note" name="note" maxlength="5000" aria-invalid="{{ $errors->has('note') ? 'true' : 'false' }}" @if ($errors->has('note')) aria-describedby="note-error" @endif>{{ old('note') }}</textarea>
                    @error('note')
                        <p class="text-sm text-red-600 dark:text-red-400" id="note-error" role="alert">{{ __($message) }}</p>
                    @enderror
                </div>
                <div>
                    <button class="rounded-lg bg-amber-600 px-5 py-2.5 font-semibold text-white hover:bg-amber-500" type="submit">{{ __('Save note') }}</button>
                </div>
            </form>
        </section>
    </div>
@endsection
