{{-- A picture from the media library, with an optional caption and link. Width: content (reading width), wide or full. --}}
@php
    use App\Services\Website\SiteLink;
    use App\Services\Website\WebsiteMediaLibrary;
    $picture = app(WebsiteMediaLibrary::class)->find($d['image'] ?? null);
    $size = in_array($d['size'] ?? 'wide', ['content', 'wide', 'full'], true) ? ($d['size'] ?? 'wide') : 'wide';
    $alt = ($d['alt'] ?? '') ?: ($picture?->alt ?? '');
    $href = filled($d['url'] ?? null) ? SiteLink::href($d['url']) : null;
@endphp
@if ($picture !== null)
    <section class="ps-section">
        <figure class="ps-figure is-{{ $size }} ps-reveal">
            @if ($href)<a href="{{ $href }}" @if (SiteLink::isExternal($d['url'])) target="_blank" rel="noopener" @endif>@endif
            <img src="{{ $picture->url() }}" alt="{{ $alt }}" width="{{ $picture->width }}" height="{{ $picture->height }}" @if ($index === 0) fetchpriority="high" @else loading="lazy" @endif decoding="async">
            @if ($href)</a>@endif
            @if (filled($d['caption'] ?? null))<figcaption>{{ $d['caption'] }}</figcaption>@endif
        </figure>
    </section>
@endif
