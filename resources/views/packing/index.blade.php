@extends('layouts.app')

@section('content')
    <div class="flex flex-col gap-6">
        <x-page-header :title="__('Scan and pack')" :subtitle="__('Scan an order, then scan each physical item using its SKU or Shopify barcode.')" />
        @if ($errors->any())<x-alert tone="error">{{ $errors->first() }}</x-alert>@endif
        <x-card><form class="flex flex-wrap items-end gap-4" method="POST" action="{{ route('packing.store') }}">@csrf
            <label>{{ __('Order number') }}<input class="mt-2 block rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950" name="order_number" value="{{ old('order_number') }}" required autofocus autocomplete="off"></label>
            <label class="py-2"><input type="checkbox" name="restart" value="1"> {{ __('Restart and clear previous scans') }}</label>
            <x-button type="submit">{{ __('Start or resume packing') }}</x-button>
        </form></x-card>
        <x-alert>{{ __('Use a scanner that types the barcode and presses Enter. Verification is local and does not create a label or fulfillment.') }}</x-alert>
        <x-data-table :headers="['Order', 'Status', 'Updated', 'Action']">
            @forelse ($sessions as $session)<tr><td class="px-4 py-3">{{ $session->order_number }}</td><td class="px-4 py-3"><x-badge :tone="$session->status === 'verified' ? 'ok' : 'warn'">{{ __($session->status === 'verified' ? 'Verified' : 'Packing') }}</x-badge></td><td class="px-4 py-3">{{ $session->updated_at }} UTC</td><td class="px-4 py-3"><x-button size="sm" :href="route('packing.show', $session)">{{ __('Open') }}</x-button></td></tr>@empty<tr><td class="p-6" colspan="4"><x-empty-state :title="__('No packing sessions yet.')" /></td></tr>@endforelse
        </x-data-table>
        {{ $sessions->links() }}
    </div>
@endsection
