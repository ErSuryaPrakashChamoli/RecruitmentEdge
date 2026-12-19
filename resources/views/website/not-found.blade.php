{{-- The website's own "page not found" (404), in the site's header and footer; its words come from Site and brand. --}}
@php
    use App\Services\Website\SiteLink;
    $info = $site->section('site');
    $tone = 'ink';
    $suggest = collect($site->menus())->filter(fn ($menu) => filled($menu['url'] ?? null))->take(4)->values();
@endphp
@extends('website.layout')

@section('main')
    <section class="ps-hero is-ink ps-on-ink is-solo is-center">
        <div class="ps-wrap ps-hero-grid">
            <div class="ps-hero-copy">
                <p class="ps-hero-pill">404</p>
                <h1 class="ps-h1">{{ $info['not_found_title'] ?: 'We could not find that page' }}</h1>
                @if (filled($info['not_found_text'] ?? null))<p class="ps-lead">{{ $info['not_found_text'] }}</p>@endif
                <div class="ps-hero-actions">
                    <a class="ps-btn ps-btn-mint" href="{{ url('/') }}">Go to the home page</a>
                    @foreach ($suggest as $menu)
                        <a class="ps-btn ps-btn-ghost" href="{{ SiteLink::href($menu['url']) }}">{{ $menu['label'] }}</a>
                    @endforeach
                </div>
            </div>
        </div>
    </section>
@endsection
