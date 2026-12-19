{{--
    The page a signed-out person sees in every staff panel (App\Filament\Pages\Auth\Concerns\UsesSignInLayout).

    Left: the product's name and logo over the public website's own hero. The hero is the website's markup and stylesheet
    (resources/css/site.css), not a copy, so the two always look alike; a banner picture takes the illustration's place.
    Edited in Website → Sign-in page. Right: the organisation's logo and name over the form (SignInOrganisation says
    whose page this is); the platform and the Website studio show their own name there.

    On a phone the left side is one slim bar. Styles: theme.css, "Sign-in".
--}}
@php
    use App\Services\Identity\SignInBrandingService;
    use App\Services\Identity\SignInOrganisation;
    use App\Services\Website\WebsiteService;

    $stage = app(WebsiteService::class)->signInStage();
    $organisation = filament()->getId() === 'admin' ? app(SignInOrganisation::class)->current() : null;
    $client = $organisation === null ? null : app(SignInBrandingService::class)->look($organisation);
    $banner = ($client['banner'] ?? null) ?: $stage['banner'];
@endphp

@push('styles')
    @vite('resources/css/site.css')
@endpush

<x-filament-panels::layout.base :livewire="$livewire ?? null">
    <div class="re-signin">
        <aside @class(['re-signin-stage ps-body ps-on-ink ps-hero is-ink', 'has-banner' => $banner !== null])>
            @if ($banner)<img class="re-signin-banner" src="{{ $banner }}" alt="" fetchpriority="high">@endif

            @include('filament.branding.product', ['stage' => $stage])

            @unless ($banner)
                <div class="re-signin-visual" aria-hidden="true">@include('website.visuals.orbit')</div>
            @endunless

            <div class="re-signin-words ps-hero-copy">
                @if ($stage['eyebrow'] !== '')<p class="ps-hero-pill">{{ $stage['eyebrow'] }}</p>@endif
                @if ($stage['headline'].$stage['highlight'] !== '')
                    <p class="ps-h1">{{ $stage['headline'] }} @if ($stage['highlight'] !== '')<em>{{ $stage['highlight'] }}</em>@endif</p>
                @endif
                @if ($stage['text'] !== '')<p class="ps-lead">{{ $stage['text'] }}</p>@endif
            </div>
        </aside>

        <main id="fi-main-content" tabindex="-1" class="re-signin-panel">
            <div class="re-signin-form">
                @if ($client)
                    @include('filament.branding.client', ['client' => $client])
                @else
                    <x-filament-panels::logo />
                @endif

                {{ $slot }}
            </div>
        </main>
    </div>
</x-filament-panels::layout.base>
