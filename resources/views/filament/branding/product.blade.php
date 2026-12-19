{{--
    The product's name and logo on the sign-in page and its previews ($stage: WebsiteService::signInStage). The uploaded
    logo, or HumIQ's mark (the same drawing as in HumIQ) for "HumIQ" and the initials for any other name.
--}}
<span class="re-product">
    @if ($stage['logo'])
        <img class="re-product-logo" src="{{ $stage['logo'] }}" alt="{{ $stage['name'] === '' ? 'Logo' : '' }}">
    @elseif ($stage['name'] === 'HumIQ')
        <svg class="re-product-mark" viewBox="0 0 32 32" aria-hidden="true" focusable="false">
            <defs>
                <linearGradient id="re-humiq-mark" x1="0" y1="0" x2="1" y2="1">
                    <stop offset="0" stop-color="#13b0a3" />
                    <stop offset="1" stop-color="#00676a" />
                </linearGradient>
            </defs>
            <rect width="32" height="32" rx="9" fill="url(#re-humiq-mark) #05716e" />
            <circle cx="16" cy="12" r="4.2" fill="#fff" />
            <path d="M8.5 24.5c1.1-4.1 4-6.4 7.5-6.4s6.4 2.3 7.5 6.4" fill="none" stroke="#c9f7ee" stroke-width="2.4" stroke-linecap="round" />
        </svg>
    @else
        <span class="re-product-mark" aria-hidden="true">{{ \App\Services\Identity\SignInBrandingService::initials($stage['name']) }}</span>
    @endif
    @if ($stage['name'] !== '')
        <span class="re-product-name">@if (str_ends_with($stage['name'], 'IQ') && mb_strlen($stage['name']) > 2){{ mb_substr($stage['name'], 0, -2) }}<b>IQ</b>@else{{ $stage['name'] }}@endif</span>
    @endif
</span>
