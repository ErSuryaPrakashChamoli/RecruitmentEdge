{{-- The brand lockup. The name takes the colour of the surface it sits on (theme.css: .re-logo). $tag: a second line, e.g. "Platform". --}}
@php
    $tag ??= config('app.company_name') ? 'by '.config('app.company_name') : null;
@endphp

<span class="re-logo">
    <svg class="re-logo-mark" viewBox="0 0 32 32" aria-hidden="true">
        <defs>
            <linearGradient id="re-mark" x1="0" y1="0" x2="1" y2="1">
                <stop offset="0" stop-color="#0f8f86" />
                <stop offset="1" stop-color="#0a4a66" />
            </linearGradient>
        </defs>
        <rect width="32" height="32" rx="8.5" fill="url(#re-mark) #0c6d7a" />
        <path d="M10 24V8.5h7a4.75 4.75 0 0 1 0 9.5h-7" fill="none" stroke="#fff" stroke-width="2.9" stroke-linejoin="round" stroke-linecap="round" />
        <path d="m16.4 18 5.3 6" fill="none" stroke="#40d9c1" stroke-width="2.9" stroke-linecap="round" />
    </svg>
    <span>
        <span class="re-logo-name">{{ $name ?? config('app.name') }}</span>
        @if ($tag)
            <span class="re-logo-tag">{{ $tag }}</span>
        @endif
    </span>
</span>
