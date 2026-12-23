<x-mail::message>
# Hello {{ $candidateName }},

Congratulations! {{ $organisationName }} is pleased to offer you the position of {{ $position }}. Please open your offer letter and read it. To accept it, tick that you agree to its terms and sign it on the same page, with your finger or mouse. You can also decline it there.

<x-mail::button :url="$url">
Read and sign your offer
</x-mail::button>

@if ($lastDate !== null)
Please answer by {{ $lastDate }}.

@endif
This link is only for you, so please do not forward it. We never ask for a payment, your bank password or an OTP.

Thanks,<br>
{{ $organisationName }}
</x-mail::message>
