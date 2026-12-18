{{-- The bar above the header: dismissed per message and remembered on the visitor's device (site.js). --}}
@if (($announcement['enabled'] ?? false) && filled($announcement['text'] ?? null))
    <div class="ps-announce" data-ps-announce="{{ substr(md5(($announcement['text'] ?? '').($announcement['link_url'] ?? '')), 0, 10) }}" role="region" aria-label="Announcement">
        <div class="ps-announce-inner">
            @if (filled($announcement['badge'] ?? null))<span class="ps-announce-badge">{{ $announcement['badge'] }}</span>@endif
            <span>{{ $announcement['text'] }}</span>
            @if (filled($announcement['link_label'] ?? null) && filled($announcement['link_url'] ?? null))
                <a href="{{ \App\Services\Website\SiteLink::href($announcement['link_url']) }}">{{ $announcement['link_label'] }} <span aria-hidden="true">→</span></a>
            @endif
        </div>
        <button type="button" class="ps-announce-close" data-ps-announce-close aria-label="Dismiss announcement">{{ svg('heroicon-m-x-mark', 'ps-icon', ['aria-hidden' => 'true']) }}</button>
    </div>
@endif
