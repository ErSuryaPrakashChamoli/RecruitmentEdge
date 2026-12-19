{{--
    The site's wordmark. With a logo in Site and brand: the logo picture (a second picture for dark backgrounds is used
    on the ink hero, in dark mode and in the footer). Without one: the application's own mark (public/favicon.svg) and the site name, its last word accented
    when the name is one capitalised pair such as "RecruitmentEdge".
--}}
@php
    use App\Services\Website\WebsiteMediaLibrary;
    $brandName = $site->name();
    $brandInfo = $site->section('site');
    $brandMedia = app(WebsiteMediaLibrary::class);
    $logo = $brandMedia->find($brandInfo['logo'] ?? null);
    $logoDark = $brandMedia->find($brandInfo['logo_on_dark'] ?? null);
    $pair = preg_match('/^(\p{Lu}\p{Ll}+)(\p{Lu}\p{Ll}+)$/u', $brandName, $match) === 1 ? [$match[1], $match[2]] : null;
@endphp
<a href="{{ url('/') }}" @class(['ps-brand', 'has-logo' => $logo !== null]) aria-label="{{ $brandName }} home">
    @if ($logo !== null)
        <img @class(['ps-brand-logo', 'is-light-only' => $logoDark !== null]) src="{{ $logo->url() }}" alt="{{ $brandName }}" width="{{ $logo->width }}" height="{{ $logo->height }}">
        @if ($logoDark)<img class="ps-brand-logo is-dark-only" src="{{ $logoDark->url() }}" alt="" width="{{ $logoDark->width }}" height="{{ $logoDark->height }}">@endif
    @else
        <svg class="ps-brand-mark" viewBox="0 0 32 32" aria-hidden="true" focusable="false">
            <path d="M10 24V8.5h7a4.75 4.75 0 0 1 0 9.5h-7" fill="none" stroke="#fff" stroke-width="2.9" stroke-linecap="round" stroke-linejoin="round" />
            <path d="m16.4 18 5.3 6" fill="none" class="ps-mark-edge" stroke-width="2.9" stroke-linecap="round" />
        </svg>
        <span class="ps-brand-word">@if ($pair){{ $pair[0] }}<span>{{ $pair[1] }}</span>@else{{ $brandName }}@endif</span>
    @endif
</a>
