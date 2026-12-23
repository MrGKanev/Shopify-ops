@extends('layouts.app')

@section('content')
    @php($input = 'mt-2 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-950')
    <div class="flex flex-col gap-6">
        <x-page-header :title="__('MCP connections')" :subtitle="__('Personal, store-scoped access for AI clients and external tools.')">
            <x-button variant="ghost" :href="route('mcp-quick-reports.index')">{{ __('Quick reports') }}</x-button>
        </x-page-header>
        @if ($errors->any())<x-alert tone="error">{{ $errors->first() }}</x-alert>@endif
        @if (filled($plainToken ?? null))<x-alert><p>{{ __('Copy this token now. It is shown only once.') }}</p><code class="mt-2 block break-all select-all">{{ $plainToken }}</code></x-alert>@endif
        <x-card>
            <h2 class="text-lg font-semibold">{{ __('Shopify Ops MCP server') }}</h2>
            <p class="mt-2 text-sm">{{ __('Use this endpoint in an HTTP MCP client with an Authorization: Bearer token header.') }}</p><code class="mt-2 block break-all select-all">{{ route('mcp.server') }}</code>
            <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ __('Tools read cases and Shopify order summaries. Write-enabled tokens can preview and confirm local case changes. Store access and user permissions are checked on every request.') }}</p>
            <form class="mt-4 grid items-end gap-4 sm:grid-cols-4" method="POST" action="{{ route('mcp-settings.tokens.store') }}">@csrf
                <label>{{ __('Token name') }}<input class="{{ $input }}" name="name" required maxlength="100" placeholder="Codex"></label>
                <label>{{ __('Token access') }}<select class="{{ $input }}" name="can_write"><option value="0">{{ __('Read only') }}</option><option value="1">{{ __('Read and update cases') }}</option></select></label>
                <label>{{ __('Expires after (days)') }}<input class="{{ $input }}" name="expires_days" type="number" value="30" min="1" max="90" required></label>
                <x-button type="submit">{{ __('Create token') }}</x-button>
            </form>
            <ul class="mt-6 flex flex-col gap-3">@foreach ($tokens as $token)<li class="flex flex-wrap items-center justify-between gap-3"><span>{{ $token->name }} · {{ __($token->can_write ? 'Read and update cases' : 'Read only') }} · {{ __('Expires') }} {{ $token->expires_at->toDateString() }}</span><form method="POST" action="{{ route('mcp-settings.tokens.destroy', $token) }}" data-confirm="{{ __('Revoke this MCP token? Clients using it will lose access immediately.') }}">@csrf @method('DELETE')<x-button type="submit" size="sm" variant="danger">{{ __('Revoke') }}</x-button></form></li>@endforeach</ul>
        </x-card>
        <x-card>
            <h2 class="text-lg font-semibold">{{ __('External MCP clients') }}</h2>
            <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ __('Shopify Catalog provides public product lookup. Klaviyo uses OAuth; connect the correct account for this store. Each tool call requires a preview and confirmation.') }}</p>
            <p class="mt-2 text-sm">{{ __('Shopify Catalog requires a public HTTPS application URL for its UCP profile.') }}</p>
            <form class="mt-4 grid items-end gap-4 sm:grid-cols-4" method="POST" action="{{ route('mcp-client.store') }}">@csrf
                <label>{{ __('Provider') }}<select class="{{ $input }}" name="provider"><option value="shopify_catalog">Shopify Catalog</option><option value="klaviyo">Klaviyo</option></select></label>
                <label>{{ __('Klaviyo account identifier (optional)') }}<input class="{{ $input }}" name="account" maxlength="100" placeholder="example-company"></label>
                <label>{{ __('External access') }}<select class="{{ $input }}" name="allow_writes"><option value="0">{{ __('Read only') }}</option>@can('manage-administration')<option value="1">{{ __('Allow confirmed Klaviyo writes') }}</option>@endcan</select></label>
                <x-button type="submit">{{ __('Save connection') }}</x-button>
            </form>
            <p class="mt-3 text-sm">{{ __('Saving a changed account or access mode clears its authorization. Reconnect afterwards.') }}</p>
            <ul class="mt-6 flex flex-col gap-4">@forelse ($connections as $connection)<li class="flex flex-wrap items-center justify-between gap-3"><div><strong>{{ $connection->provider === 'klaviyo' ? 'Klaviyo' : 'Shopify Catalog' }}</strong> {{ $connection->account }} · {{ __($connection->allow_writes ? 'Writes enabled' : 'Read only') }}</div><div class="flex flex-wrap gap-2"><x-button size="sm" :href="route('mcp-client.show', $connection)">{{ __('Browse tools') }}</x-button>@if ($connection->provider === 'klaviyo')<form method="POST" action="{{ route('mcp-client.connect', $connection) }}">@csrf<x-button type="submit" size="sm" variant="ghost">{{ __('Connect with OAuth') }}</x-button></form>@endif<form method="POST" action="{{ route('mcp-client.destroy', $connection) }}" data-confirm="{{ __('Remove this connection and its stored credentials?') }}">@csrf @method('DELETE')<x-button type="submit" size="sm" variant="danger">{{ __('Disconnect') }}</x-button></form></div></li>@empty<li><x-empty-state :title="__('No external connections yet.')" /></li>@endforelse</ul>
        </x-card>
    </div>
@endsection
