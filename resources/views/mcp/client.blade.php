@extends('layouts.app')

@section('content')
    <div class="flex flex-col gap-6">
        <x-page-header :title="($connection->provider === 'klaviyo' ? 'Klaviyo' : 'Shopify Catalog').' MCP'" :subtitle="__('Review a tool and its arguments before allowing it to run.')"><x-button variant="ghost" :href="route('mcp-settings.index')">{{ __('MCP connections') }}</x-button></x-page-header>
        @if ($errors->any())<x-alert tone="error">{{ $errors->first() }}</x-alert>@endif
        @if ($failure)<x-alert tone="warn">{{ $failure }}</x-alert>@endif
        @if ($preview)
            <x-card><h2 class="text-lg font-semibold">{{ __('Confirm tool execution') }}</h2><p class="mt-2 font-semibold">{{ $preview['tool'] }}</p><pre class="mt-4 overflow-auto rounded-lg bg-slate-100 p-4 text-sm dark:bg-slate-950">{{ json_encode((object) $preview['arguments'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre><p class="mt-3 text-sm">{{ __('These exact arguments will be sent to this external account. Confirmation expires after 10 minutes and can be used once.') }}</p>
                <form class="mt-4 flex flex-wrap items-center gap-4" method="POST" action="{{ route('mcp-client.call', $connection) }}">@csrf<input type="hidden" name="preview_id" value="{{ $preview['id'] }}"><label><input type="checkbox" name="confirm" value="1" required> {{ __('I approve this tool and these arguments') }}</label><x-button type="submit">{{ __('Execute confirmed tool') }}</x-button><x-button variant="ghost" :href="route('mcp-client.show', $connection)">{{ __('Cancel') }}</x-button></form>
            </x-card>
        @elseif ($result)
            <x-card><h2 class="text-lg font-semibold">{{ __($result->isError ? 'Tool reported an error' : 'Tool result') }}</h2><pre class="mt-4 max-h-160 overflow-auto whitespace-pre-wrap break-words rounded-lg bg-slate-100 p-4 text-sm dark:bg-slate-950">{{ mb_substr(json_encode(['content' => $result->content, 'structuredContent' => $result->structuredContent], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 100000) }}</pre><x-button class="mt-4" :href="route('mcp-client.show', $connection)">{{ __('Browse tools') }}</x-button></x-card>
        @else
            <div class="flex flex-col gap-4">
                @forelse ($tools as $tool)<x-card><h2 class="text-lg font-semibold">{{ $tool->title ?: $tool->name }}</h2><p class="mt-2 whitespace-pre-wrap text-sm">{{ $tool->description }}</p><details class="mt-3 text-sm"><summary class="cursor-pointer">{{ __('Argument schema') }}</summary><pre class="mt-2 overflow-auto">{{ json_encode($tool->inputSchema, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre></details>
                    <form class="mt-4 flex flex-col gap-3" method="POST" action="{{ route('mcp-client.preview', $connection) }}">@csrf<input type="hidden" name="tool" value="{{ $tool->name }}"><label>{{ __('Arguments (JSON object)') }}<textarea class="mt-2 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 font-mono text-sm dark:border-slate-700 dark:bg-slate-950" name="arguments" required maxlength="16000" rows="3">{}</textarea></label><x-button type="submit">{{ __('Preview tool call') }}</x-button></form>
                </x-card>@empty<x-empty-state :title="__('No permitted tools available.')">{{ __('Connect the account and check its access permissions.') }}</x-empty-state>@endforelse
            </div>
        @endif
    </div>
@endsection
