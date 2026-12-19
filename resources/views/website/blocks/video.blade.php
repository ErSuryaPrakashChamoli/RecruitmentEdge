{{--
    A YouTube or Vimeo video (App\Services\Website\VideoEmbed). The player is only loaded when the visitor presses play
    (site.js swaps the poster for the player), so opening the page never contacts the video provider. Without JavaScript
    the poster links to the video.
--}}
@php
    use App\Services\Website\VideoEmbed;
    use App\Services\Website\WebsiteMediaLibrary;
    $video = VideoEmbed::parse($d['url'] ?? null);
    $poster = app(WebsiteMediaLibrary::class)->find($d['poster'] ?? null);
    $title = ($d['title'] ?? '') ?: (($d['heading'] ?? '') ?: 'Video');
@endphp
@if ($video !== null)
    <section class="ps-section">
        <div class="ps-wrap">
            @include('website.blocks._head', ['d' => $d, 'center' => true])
            <figure class="ps-video ps-reveal">
                <a class="ps-video-frame" href="{{ $video['watch'] }}" target="_blank" rel="noopener" data-ps-video="{{ $video['embed'] }}" data-title="{{ $title }}">
                    @if ($poster)<img src="{{ $poster->url() }}" alt="" width="{{ $poster->width }}" height="{{ $poster->height }}" loading="lazy" decoding="async">@endif
                    <span class="ps-video-play" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M8 5.14v13.72a1 1 0 0 0 1.5.86l11-6.86a1 1 0 0 0 0-1.72l-11-6.86A1 1 0 0 0 8 5.14Z"/></svg></span>
                    <span class="ps-video-label">Play: {{ $title }} <small>({{ $video['provider'] }})</small></span>
                </a>
                @if (filled($d['caption'] ?? null))<figcaption>{{ $d['caption'] }}</figcaption>@endif
            </figure>
        </div>
    </section>
@endif
