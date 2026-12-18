{{--
    The blog's front page and its category pages (/{base}, /{base}/category/{category}). $posts: a paginator of visible
    posts, $categories: slug => {name, count}, $category: the open category's slug or null.
--}}
@php
    $blog = $site->blog();
    $base = $site->blogBase();
    $tone = 'light';
@endphp
@extends('website.layout')

@section('main')
    <section class="ps-section ps-blog-head">
        <div class="ps-wrap">
            <div class="ps-section-head is-center">
                @if (filled($blog['eyebrow'] ?? null))<p class="ps-eyebrow">{{ $blog['eyebrow'] }}</p>@endif
                <h1 class="ps-h2">{{ $categoryName ?? ($blog['title'] ?: 'Blog') }}</h1>
                @if ($categoryName === null && filled($blog['intro'] ?? null))<p class="ps-lead">{{ $blog['intro'] }}</p>@endif
            </div>
            @if ($categories !== [])
                <nav class="ps-blog-cats" aria-label="Categories">
                    <a href="{{ url('/'.$base) }}" @if ($category === null) aria-current="page" @endif>All</a>
                    @foreach ($categories as $catSlug => $cat)
                        <a href="{{ url('/'.$base.'/category/'.$catSlug) }}" @if ($category === $catSlug) aria-current="page" @endif>{{ $cat['name'] }} <span>{{ $cat['count'] }}</span></a>
                    @endforeach
                </nav>
            @endif
        </div>
    </section>
    <section class="ps-section">
        <div class="ps-wrap">
            @if ($posts->isEmpty())
                <p class="ps-blog-empty">No articles here yet. Check back soon.</p>
            @else
                <div class="ps-posts">
                    @foreach ($posts as $post)
                        @include('website.blog.card', ['post' => $post, 'site' => $site])
                    @endforeach
                </div>
                @if ($posts->lastPage() > 1)
                    @php
                        $path = '/'.$base.($category !== null ? '/category/'.$category : '');
                    @endphp
                    <nav class="ps-pager" aria-label="Pages">
                        @if ($posts->currentPage() > 1)<a href="{{ url($path).($posts->currentPage() > 2 ? '?page='.($posts->currentPage() - 1) : '') }}" rel="prev">← Newer</a>@endif
                        <span>Page {{ $posts->currentPage() }} of {{ $posts->lastPage() }}</span>
                        @if ($posts->hasMorePages())<a href="{{ url($path).'?page='.($posts->currentPage() + 1) }}" rel="next">Older →</a>@endif
                    </nav>
                @endif
            @endif
        </div>
    </section>
@endsection
