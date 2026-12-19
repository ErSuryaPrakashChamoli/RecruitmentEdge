{{-- The organisation's logo (or its initials) and name over the sign-in form. $client: SignInBrandingService::look --}}
<div class="re-client">
    @if ($client['logo'])
        <img class="re-client-logo" src="{{ $client['logo'] }}" alt="">
    @else
        <span class="re-client-initials" aria-hidden="true">{{ $client['initials'] }}</span>
    @endif
    <span class="re-client-name">{{ $client['name'] }}</span>
</div>
