{{-- The signed-in platform operator's name in the top bar, a link to their own account. --}}
@if ($user = filament()->auth()->user())
    <a href="{{ filament()->getProfileUrl() }}" class="re-operator-name" title="{{ filament()->getUserName($user) }}">{{ filament()->getUserName($user) }}</a>
@endif
