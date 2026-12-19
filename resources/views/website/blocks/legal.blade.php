{{--
    Legal document (App\Services\Website\SiteLegal): the page's h1, introduction and date; a table of contents (a sticky
    side list on wide screens, a fold-out list on phones; both plain links, no JavaScript); an "At a glance" summary; and
    numbered sections with stable anchors (e.g. /privacy-policy#sharing).

    Text is Markdown with HTML escaped; {tokens} come from Website → Legal details, and a detail that is not set reads
    "[to be confirmed]".
--}}
@php
    use App\Services\Website\SiteLegal;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Str;
    $sections = array_values(array_filter((array) ($d['sections'] ?? []), fn ($section) => is_array($section) && filled($section['heading'] ?? null)));
    $used = [];
    foreach ($sections as $i => $section) {
        $anchor = Str::slug((string) (($section['anchor'] ?? '') ?: $section['heading'])) ?: 'section-'.($i + 1);
        $sections[$i]['anchor'] = isset($used[$anchor]) ? $anchor.'-'.($i + 1) : $anchor;
        $used[$anchor] = true;
    }
    $summary = array_values(array_filter((array) ($d['summary'] ?? []), fn ($point) => is_array($point) && filled($point['text'] ?? null)));
    $updated = rescue(fn () => filled($d['updated'] ?? null) ? Carbon::parse((string) $d['updated']) : null, null, false);
    $titleId = 'ps-legal-title-'.$index;
    $tag = $index === 0 ? 'h1' : 'h2';
@endphp
<section class="ps-section ps-legal" aria-labelledby="{{ $titleId }}">
    <div class="ps-wrap">
        <header class="ps-legal-head">
            @if (filled($d['eyebrow'] ?? null))<p class="ps-eyebrow">{{ $d['eyebrow'] }}</p>@endif
            <{{ $tag }} class="ps-h1" id="{{ $titleId }}">{{ ($d['title'] ?? '') ?: ($page['title'] ?? '') }}</{{ $tag }}>
            @if (filled($d['intro'] ?? null))<p class="ps-lead">{{ SiteLegal::fill($site, (string) $d['intro']) }}</p>@endif
            @if ($updated)<p class="ps-legal-date">Last updated <time datetime="{{ $updated->toDateString() }}">{{ $updated->format('j F Y') }}</time></p>@endif
        </header>

        <div @class(['ps-legal-layout', 'has-toc' => count($sections) > 1])>
            @if (count($sections) > 1)
                <nav class="ps-legal-toc" aria-label="Contents">
                    <details open>
                        <summary>Contents</summary>
                        <ol>@foreach ($sections as $section)<li><a href="#{{ $section['anchor'] }}">{{ $section['heading'] }}</a></li>@endforeach</ol>
                    </details>
                </nav>
            @endif

            <div class="ps-legal-body">
                @if ($summary !== [])
                    <aside class="ps-legal-summary" aria-labelledby="{{ $titleId }}-glance">
                        <h2 id="{{ $titleId }}-glance">At a glance</h2>
                        <ul>@foreach ($summary as $point)<li>{{ SiteLegal::fill($site, (string) $point['text']) }}</li>@endforeach</ul>
                    </aside>
                @endif

                @foreach ($sections as $i => $section)
                    <section class="ps-legal-section" id="{{ $section['anchor'] }}" aria-labelledby="{{ $section['anchor'] }}-title">
                        <h2 id="{{ $section['anchor'] }}-title"><span class="ps-legal-num">{{ $i + 1 }}.</span> {{ $section['heading'] }}</h2>
                        <div class="ps-prose">{!! Str::markdown(SiteLegal::fill($site, (string) ($section['body'] ?? '')), ['html_input' => 'escape', 'allow_unsafe_links' => false, 'max_nesting_level' => 10]) !!}</div>
                    </section>
                @endforeach
            </div>
        </div>
    </div>
</section>
