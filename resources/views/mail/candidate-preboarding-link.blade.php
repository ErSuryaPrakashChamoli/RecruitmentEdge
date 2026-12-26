<x-mail::message>
# Hello {{ $candidateName }},

@if ($corrections !== [])
{{ $isReminder ? 'We are still waiting for you to correct' : 'Thank you for your joining details. Please correct' }} the following{{ $hasJoined ? '' : ', so that we can get ready for you to join '.$organisationName.($joiningDate !== null ? ' on '.$joiningDate : '') }}:

@foreach ($corrections as $correction)
- {{ str($correction)->squish() }}
@endforeach

Open your joining details, make the change or upload the new document, and press "Submit to HR" again.
@elseif ($hasJoined)
Please open your joining details, check them, make any change that is needed and press "Submit to HR" again.
@else
@if ($isReminder)
We are still waiting for your joining details, so that we can get ready for you to join {{ $organisationName }}{{ $joiningDate !== null ? ' on '.$joiningDate : '' }}. Please fill in what is missing and press "Submit to HR".
@else
We are getting ready for you to join {{ $organisationName }}{{ $joiningDate !== null ? ' on '.$joiningDate : '' }}. Please fill in your joining details: personal details, address, family, education, experience, {{ \App\Services\ClientRegion::isIndia() ? 'PAN and Aadhaar number' : 'national ID or passport number' }}, and upload your documents. You can save and come back as often as you like.
@endif
@endif

<x-mail::button :url="$url">
{{ $hasPassword ? ($corrections !== [] ? 'Open your details' : 'Fill in your details') : 'Set a password and start' }}
</x-mail::button>

@if (! $hasPassword)
This link expires in 48 hours and can only be used once. If it has expired, use "Forgot password" on the candidate portal.

@endif
We never ask for your bank password, card details or an OTP, by email or phone.

Thanks,<br>
{{ $organisationName }}
</x-mail::message>
