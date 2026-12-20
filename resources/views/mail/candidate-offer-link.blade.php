<x-mail::message>
# Hello {{ $candidateName }},

Congratulations! {{ $organisationName }} is pleased to offer you the position of {{ $position }}. Please read your offer, then accept or decline it on the same page.

<x-mail::button :url="$url">
Read and answer your offer
</x-mail::button>

@if ($lastDate !== null)
Please answer by {{ $lastDate }}.

@endif
This link is only for you, so please do not forward it. We never ask for a payment, your bank password or an OTP.

Thanks,<br>
{{ $organisationName }}
</x-mail::message>
