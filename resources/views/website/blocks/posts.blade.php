{{-- The latest blog posts (optionally from one category), shown only while the blog is on. --}}
@php
    use App\Services\Website\WebsitePostService;
    $latest = $site->blogEnabled() ? app(WebsitePostService::class)->latest((int) ($d['count'] ?? 3), ($d['category'] ?? '') ?: null) : collect();
@endphp
@if ($latest->isNotEmpty())
    <section @class(['ps-section', 'is-tint' => ($d['tone'] ?? 'light') === 'tint'])>
        <div class="ps-wrap">
            @include('website.blocks._head', ['d' => $d, 'center' => true])
            <div class="ps-posts">
                @foreach ($latest as $item)
                    @include('website.blog.card', ['post' => $item, 'site' => $site])
                @endforeach
            </div>
            @if (filled($d['link_label'] ?? null))
                <p class="ps-posts-more"><a class="ps-link" href="{{ url('/'.$site->blogBase()) }}">{{ $d['link_label'] }} <span class="ps-arrow" aria-hidden="true">→</span></a></p>
            @endif
        </div>
    </section>
@endif
