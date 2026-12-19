<x-mail::message>
# Hello {{ $candidateName }},

Thank you for your interest in {{ $organisationName }}. Before your interview, please fill in a short form about yourself, your education and your work. It takes about five minutes and works on your phone. At the end you take a photo of yourself and sign with your finger.

<x-mail::button :url="$url">
Fill in the form
</x-mail::button>

This link is only for you and works for {{ $validDays }} days. We never ask for your bank details, a password or an OTP.

Thanks,<br>
{{ $recruiterName }}<br>
{{ $organisationName }}
</x-mail::message>
