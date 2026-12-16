@extends('layouts.app')

@section('content')
    <div class="flex flex-col gap-6">
        <x-page-header :title="__('Scan and pack').' · '.$session->order_number" :subtitle="__('One scan records one unit. All expected quantities must match before verification.')"><x-button variant="ghost" :href="route('packing.index')">{{ __('Packing sessions') }}</x-button></x-page-header>
        @if ($errors->any())<x-alert tone="error" role="alert">{{ $errors->first() }}</x-alert>@endif
        @if ($session->status === 'verified')
            <x-alert>{{ __('Verified at') }} {{ $session->verified_at }} UTC. {{ __('This records the order state at verification time. Recheck if the order changes before dispatch.') }}</x-alert>
        @else
            <x-card><form class="flex flex-wrap items-end gap-4" method="POST" action="{{ route('packing.scan', $session) }}">@csrf
                <input type="hidden" name="generation" value="{{ $session->generation }}">
                <input type="hidden" name="token" value="{{ \Illuminate\Support\Str::uuid() }}">
                <label class="grow">{{ __('Scan SKU or barcode') }}<input class="mt-2 w-full rounded-lg border border-slate-300 bg-white px-3 py-3 text-lg dark:border-slate-700 dark:bg-slate-950" name="code" required autofocus autocomplete="off" maxlength="255"></label>
                <x-button type="submit">{{ __('Record scan') }}</x-button>
            </form></x-card>
        @endif
        <x-data-table :headers="['Item', 'SKU', 'Barcode', 'Required', 'Scanned']">
            @foreach ($session->lines as $line)<tr><td class="px-4 py-3">{{ $line['name'] }}</td><td class="px-4 py-3">{{ $line['sku'] ?: '—' }}</td><td class="px-4 py-3">{{ $line['barcode'] ?: '—' }}</td><td class="px-4 py-3">{{ $line['quantity'] }}</td><td class="px-4 py-3"><x-badge :tone="$line['quantity'] === $line['scanned'] ? 'ok' : 'warn'">{{ $line['scanned'] }}</x-badge></td></tr>@endforeach
        </x-data-table>
        @if ($session->status !== 'verified')<form method="POST" action="{{ route('packing.verify', $session) }}">@csrf<input type="hidden" name="generation" value="{{ $session->generation }}"><x-button type="submit" :disabled="!$session->complete()">{{ __('Recheck order and verify package') }}</x-button></form>@endif
        <x-card>
            <h2 id="packing-measurements" class="mb-4 text-lg font-semibold">{{ __('Measured packages') }}</h2>
            <form method="POST" action="{{ route('packing.measure', $session) }}" class="grid gap-4 sm:grid-cols-3" aria-labelledby="packing-measurements">
                @csrf
                <input type="hidden" name="generation" value="{{ $session->generation }}">
                <input type="hidden" name="submission_id" value="{{ \Illuminate\Support\Str::uuid() }}">
                @foreach (['package_number' => ['Package number', 100], 'weight_g' => ['Weight (g)', 1000000], 'length_mm' => ['Length (mm)', 10000], 'width_mm' => ['Width (mm)', 10000], 'height_mm' => ['Height (mm)', 10000]] as $field => [$label, $maximum])
                    <label class="flex flex-col gap-1" for="measure-{{ $field }}">{{ __($label) }}
                        <input class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" id="measure-{{ $field }}" name="{{ $field }}" type="number" min="1" max="{{ $maximum }}" step="1" value="{{ old($field, $field === 'package_number' ? 1 : '') }}" required>
                    </label>
                @endforeach
                <label class="flex flex-col gap-1" for="measure-package-type">{{ __('Package type (optional)') }}
                    <input class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" id="measure-package-type" name="package_type" value="{{ old('package_type') }}" maxlength="80">
                </label>
                <label class="flex flex-col gap-1" for="measure-package-tracking">{{ __('Package label tracking number (optional)') }}
                    <input class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950"
                        id="measure-package-tracking" name="package_tracking" value="{{ old('package_tracking') }}" maxlength="100" aria-describedby="measure-package-tracking-help">
                    <span id="measure-package-tracking-help" class="text-sm">{{ __('Use the tracking number printed on this package label.') }}</span>
                </label>
                <div class="sm:col-span-3"><x-button type="submit">{{ __('Record measurement') }}</x-button></div>
            </form>
        </x-card>
        <x-data-table :headers="['Package', 'Generation', 'Weight (g)', 'Dimensions (mm)', 'Recorded at']" :rows="$measurements" empty="No package measurements recorded.">
            @foreach ($measurements as $measurement)
                <tr>
                    <td class="px-4 py-3">{{ $measurement->package_number }} {{ $measurement->package_type }}</td>
                    <td class="px-4 py-3">{{ $measurement->generation }}</td>
                    <td class="px-4 py-3">{{ $measurement->weight_g }}</td>
                    <td class="px-4 py-3">{{ $measurement->length_mm }} × {{ $measurement->width_mm }} × {{ $measurement->height_mm }}</td>
                    <td class="px-4 py-3">{{ $measurement->created_at }}</td>
                </tr>
            @endforeach
        </x-data-table>
        {{ $measurements->links() }}
        <form class="flex flex-wrap items-center gap-3" method="POST" action="{{ route('packing.store') }}">@csrf<input type="hidden" name="order_number" value="{{ $session->order_number }}"><label><input type="checkbox" name="restart" value="1" required> {{ __('Clear scans and previous verification') }}</label><x-button type="submit" variant="danger">{{ __('Restart packing') }}</x-button></form>
    </div>
@endsection
