<x-mail::message>
# Hello {{ $candidateName }},

Your verification code is {{ $code }}

@if ($forOffer)
Enter it on the page of your offer to accept or decline it. It expires in {{ $validMinutes }} minutes and works once. Requesting a new code cancels this one.

Do not give this code to anyone, not even to your recruiter: whoever has it can answer the offer for you. If you didn't ask for it, you can ignore this email.
@else
Enter it in the candidate portal to continue. It expires in {{ $validMinutes }} minutes and works once. Requesting a new code cancels this one.

If you didn't ask for a code, you can ignore this email — nobody can use it without also being signed in to your portal account.
@endif

Thanks,<br>
{{ $organisationName }}
</x-mail::message>
