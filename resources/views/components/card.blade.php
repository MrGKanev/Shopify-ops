{{-- Pass `as` (e.g. "article", "section") when the card is a semantic element rather than a plain container. --}}
@props(['padding' => 'p-5', 'as' => 'div'])
@php($cardElement = in_array($as, ['div', 'article', 'section', 'aside'], true) ? $as : 'div')
<{{ $cardElement }} {{ $attributes->merge(['class' => trim("rounded-xl border border-slate-200 bg-white {$padding} dark:border-slate-800 dark:bg-slate-900")]) }}>
    {{ $slot }}
</{{ $cardElement }}>
