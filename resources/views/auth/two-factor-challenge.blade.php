@extends('layouts.guest')

@section('content')
    <main class="mx-auto max-w-md space-y-6 p-8">
        <x-page-header title="{{ __('Two-factor authentication') }}" />
        <x-card>
            <form class="space-y-4" method="POST" action="{{ route('two-factor.login.store') }}">
                @csrf
                @error('code')<x-alert tone="error">{{ $message }}</x-alert>@enderror
                @error('recovery_code')<x-alert tone="error">{{ $message }}</x-alert>@enderror
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium" for="code">{{ __('Authenticator code') }}</label>
                    <input class="w-full rounded border p-2 dark:border-slate-700 dark:bg-slate-950" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" autofocus @error('code') aria-invalid="true" @enderror>
                </div>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium" for="recovery_code">{{ __('Or recovery code') }}</label>
                    <input class="w-full rounded border p-2 dark:border-slate-700 dark:bg-slate-950" id="recovery_code" name="recovery_code" autocomplete="off" @error('recovery_code') aria-invalid="true" @enderror>
                </div>
                <x-button type="submit">{{ __('Continue') }}</x-button>
            </form>
        </x-card>
    </main>
@endsection
