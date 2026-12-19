{{--
    A public website page (App\Http\Controllers\Website\SiteController). $site: SiteContent, $page: the page's array,
    $meta: SiteMeta::forPage, $preview: the website team looking at the draft. Every text is escaped; links go through
    SiteLink::href. Shell: website/layout. Styles: resources/css/site.css (ps-*); behaviour: resources/js/site.js.
--}}
@php
    use App\Services\Website\SiteDefaults;
    $blocks = array_values(array_filter((array) ($page['blocks'] ?? []), fn ($block) => is_array($block) && array_key_exists($block['type'] ?? '', SiteDefaults::BLOCKS)));
    $first = $blocks[0] ?? null;
    $tone = ($first['type'] ?? null) === 'hero' && (($first['data']['tone'] ?? 'ink') === 'ink') ? 'ink' : 'light';
    $previewNote = ($page['status'] ?? 'published') === 'hidden' ? ' (this page is hidden from visitors)' : '';
    // Heroes, contact forms and legal documents carry the page's h1 when they come first; any other page gets one here.
    $hasHeading = in_array($first['type'] ?? null, ['hero', 'contact', 'legal'], true);
@endphp
@extends('website.layout')

@section('main')
    @if ($blocks !== [] && ! $hasHeading)<h1 class="ps-sr">{{ $page['title'] ?? '' }}</h1>@endif
    @forelse ($blocks as $i => $block)
        @include('website.blocks.'.$block['type'], ['d' => (array) ($block['data'] ?? []), 'index' => $i, 'site' => $site])
    @empty
        <section class="ps-section"><div class="ps-wrap ps-section-head"><h1 class="ps-h2">{{ $page['title'] ?? '' }}</h1></div></section>
    @endforelse
@endsection
