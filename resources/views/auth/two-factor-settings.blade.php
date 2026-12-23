@extends('layouts.app')

@section('content')
    <div class="mx-auto max-w-xl space-y-6">
        <x-page-header title="{{ __('Two-factor authentication') }}" subtitle="Protect your account with an authenticator app." />
        @if (auth()->user()->hasEnabledTwoFactorAuthentication())
            <x-alert tone="ok">{{ __('Two-factor authentication is enabled. Store these recovery codes somewhere safe.') }}</x-alert>
            <x-card><ul class="grid grid-cols-2 gap-2 font-mono text-sm">@foreach(auth()->user()->recoveryCodes() as $code)<li>{{ $code }}</li>@endforeach</ul></x-card>
            <form method="POST" action="{{ route('two-factor.disable') }}" data-confirm="{{ __('Disable two-factor authentication for your account?') }}">@csrf @method('DELETE')<x-button type="submit" variant="danger">{{ __('Disable two-factor authentication') }}</x-button></form>
        @elseif (auth()->user()->two_factor_secret)
            <x-card class="space-y-4">
                <p>{{ __('Scan this code with Google Authenticator, 1Password, or another authenticator app, then enter its six-digit code.') }}</p>
                <div class="w-fit rounded-xl bg-white p-4">{!! auth()->user()->twoFactorQrCodeSvg() !!}</div>
                <form method="POST" action="{{ route('two-factor.confirm') }}" class="space-y-3">
                    @csrf
                    <label class="block text-sm font-medium" for="two-factor-code">{{ __('Authenticator code') }}</label>
                    <div class="flex gap-3">
                        <input class="rounded-lg border px-3 py-2 dark:border-slate-700 dark:bg-slate-950" id="two-factor-code" name="code" inputmode="numeric" autocomplete="one-time-code" required @error('code', 'confirmTwoFactorAuthentication') aria-invalid="true" aria-describedby="two-factor-code-error" @enderror>
                        <x-button type="submit">{{ __('Confirm') }}</x-button>
                    </div>
                    @error('code', 'confirmTwoFactorAuthentication')<x-alert tone="error" id="two-factor-code-error">{{ $message }}</x-alert>@enderror
                </form>
            </x-card>
        @else
            <form method="POST" action="{{ route('two-factor.enable') }}">@csrf <x-button type="submit">{{ __('Enable two-factor authentication') }}</x-button></form>
        @endif
    </div>
@endsection
