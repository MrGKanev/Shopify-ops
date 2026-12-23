{{--
    Plain-text slot content is passed through __(); markup in the slot (lists,
    <strong>, <code>) is rendered as-is, matching the x-button convention.
    A plain-text slot arrives already escaped by {{ }}, so it is decoded first and
    escaped exactly once on output (no double-escaped &amp;, and no raw HTML).
--}}
@props(['tone' => 'ok'])
@php
    $tones = [
        'ok' => 'bg-emerald-50 text-emerald-800 border-emerald-200 dark:bg-emerald-950 dark:text-emerald-200 dark:border-emerald-800',
        'warn' => 'bg-amber-50 text-amber-800 border-amber-200 dark:bg-amber-950 dark:text-amber-200 dark:border-amber-800',
        'error' => 'bg-red-50 text-red-800 border-red-200 dark:bg-red-950 dark:text-red-200 dark:border-red-800',
    ];
    $alertText = trim((string) $slot);
    $alertHasMarkup = str_contains($alertText, '<');
@endphp
<div {{ $attributes->merge(['class' => "rounded-xl border p-4 {$tones[$tone]}"]) }} role="alert">@if ($alertHasMarkup){!! $slot !!}@else{{ __(html_entity_decode($alertText, ENT_QUOTES | ENT_HTML5, 'UTF-8')) }}@endif</div>
