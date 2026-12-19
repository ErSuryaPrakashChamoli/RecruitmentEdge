{{-- One blog post as a card (blog index, categories, related posts and the "Latest blog posts" section). --}}
@php
    $cover = app(\App\Services\Website\WebsiteMediaLibrary::class)->find($post->cover);
    $base = $site->blogBase();
@endphp
<article class="ps-post-card ps-reveal">
    <a href="{{ url('/'.$base.'/'.$post->slug) }}" class="ps-post-card-link">
        <span class="ps-post-card-cover">
            @if ($cover)
                <img src="{{ $cover->url() }}" alt="" width="{{ $cover->width }}" height="{{ $cover->height }}" loading="lazy" decoding="async">
            @else
                <span class="ps-post-card-art" aria-hidden="true">{{ mb_substr($post->title, 0, 1) }}</span>
            @endif
        </span>
        <span class="ps-post-card-body">
            <span class="ps-post-meta">
                @if ($post->category)<span class="ps-post-cat">{{ $post->category }}</span>@endif
                <time datetime="{{ $post->published_at?->toDateString() }}">{{ $post->published_at?->format('j M Y') }}</time>
                <span>· {{ $post->readingMinutes() }} min read</span>
            </span>
            <strong class="ps-post-card-title">{{ $post->title }}</strong>
            @if ($post->excerpt)<span class="ps-post-card-text">{{ $post->excerpt }}</span>@endif
        </span>
    </a>
</article>
