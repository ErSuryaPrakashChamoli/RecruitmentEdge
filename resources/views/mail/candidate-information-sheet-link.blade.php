<x-mail::message>
# Hello {{ $candidateName }},

@if ($changes === null)
Thank you for your interest in {{ $organisationName }}. Before your interview, please fill in a short form about yourself, your education and your work. It takes about five minutes and works on your phone. At the end you take a photo of yourself and sign with your finger. Please keep your {{ $needsAadhaar ? 'Aadhaar card and your ' : '' }}resume (PDF or Word file) ready.
@else
Thank you for your information form for {{ $organisationName }}. Please change this in it: **{{ $changes }}**. The rest of the form stays as you sent it, and you sign once more at the end.
@if (filled($note))

{{ $recruiterName }} writes: {{ $note }}
@endif
@endif

<x-mail::button :url="$url">
{{ $changes === null ? 'Fill in the form' : 'Change the form' }}
</x-mail::button>

This link is only for you and works for {{ $validHours }} hours. We never ask for your bank details, a password or an OTP.

Thanks,<br>
{{ $recruiterName }}<br>
{{ $organisationName }}
</x-mail::message>
