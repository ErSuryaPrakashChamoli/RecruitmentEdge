<x-mail::message>
# {{ $title }}

{{ $text }}

@if ($url !== null)
<x-mail::button :url="$url">
Open in {{ config('app.name') }}
</x-mail::button>
@endif

You receive this by email because it should not wait. It is also under the bell in {{ config('app.name') }}.

{{ $tenantName }}<br>
{{ config('app.name') }}
</x-mail::message>
