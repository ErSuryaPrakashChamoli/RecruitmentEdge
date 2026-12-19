{{-- The sign-in page in small. $stage: WebsiteService::signInStage · $client: SignInBrandingService::look, or null · $notice, $help (optional) --}}
@php($banner = ($client['banner'] ?? null) ?: $stage['banner'])
<div class="re-signin-preview" role="img" aria-label="Preview of the sign-in page">
    <div @class(['re-signin-preview-stage', 'has-banner' => $banner !== null])>
        @if ($banner)<img class="re-signin-banner" src="{{ $banner }}" alt="">@endif
        @include('filament.branding.product', ['stage' => $stage])
        <p>{{ $stage['headline'] }} <em>{{ $stage['highlight'] }}</em></p>
    </div>
    <div class="re-signin-preview-form">
        @if ($client) @include('filament.branding.client', ['client' => $client]) @endif
        <b>Sign in</b>
        @if (filled($notice ?? null))<span class="re-signin-preview-notice">{{ $notice }}</span>@endif
        <i></i><i></i><i class="is-button"></i>
        @if (filled($help ?? null))<u>{{ $help }}</u>@endif
    </div>
</div>
