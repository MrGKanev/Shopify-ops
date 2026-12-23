{{--
    Title and plain-text slot arrive already escaped ({{ }} in component attributes and slots),
    so they are decoded once, translated and escaped exactly once. Markup in the slot (e.g. a link) renders as-is.
--}}
@props(['icon' => '—', 'title' => null])
@php
    $emptyText = trim((string) $slot);
    $emptyHasMarkup = str_contains($emptyText, '<');
@endphp
<div {{ $attributes->merge(['class' => 'rounded-xl border border-dashed border-slate-300 p-10 text-center text-slate-500 dark:border-slate-700 dark:text-slate-400']) }}>
    <div class="text-3xl">{{ $icon }}</div>
    @if ($title)
        <h3 class="mt-3 text-base font-semibold text-slate-700 dark:text-slate-300">{{ __(html_entity_decode((string) $title, ENT_QUOTES | ENT_HTML5, 'UTF-8')) }}</h3>
    @endif
    <p class="mt-1 text-sm">@if ($emptyHasMarkup){!! $slot !!}@else{{ __(html_entity_decode($emptyText, ENT_QUOTES | ENT_HTML5, 'UTF-8')) }}@endif</p>
</div>
