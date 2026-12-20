{{-- A link that opens nothing: $expiredFrom is the recruiter who can send it again, when only its time has run out. --}}
<x-portal.layout title="Link not active" section="Information form" :home="url()->current()">
    <x-portal.card :title="isset($expiredFrom) ? 'This link has expired' : 'This link is not active'">
        @isset($expiredFrom)
            <p class="text-base">It worked for {{ \App\Services\InformationSheets\InformationSheetLinks::VALID_HOURS }} hours. Please ask {{ $expiredFrom }} to send it to you again.</p>
        @else
            <p class="text-base">Please ask your recruiter for a new link. If you typed the address yourself, check every letter.</p>
        @endisset
    </x-portal.card>
</x-portal.layout>
