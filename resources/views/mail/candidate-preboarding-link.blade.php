<x-mail::message>
# Hello {{ $candidateName }},

We are getting ready for you to join {{ $organisationName }}{{ $joiningDate !== null ? ' on '.$joiningDate : '' }}. Please fill in your joining details: personal details, address, family, education, experience, {{ \App\Services\ClientRegion::isIndia() ? 'PAN and the last four digits of your Aadhaar' : 'national ID or passport number' }}, and upload your documents. You can save and come back as often as you like.

<x-mail::button :url="$url">
{{ $hasPassword ? 'Fill in your details' : 'Set a password and start' }}
</x-mail::button>

@if (! $hasPassword)
This link expires in 48 hours and can only be used once. If it has expired, use "Forgot password" on the candidate portal.

@endif
We never ask for your bank password, card details or an OTP, by email or phone.

Thanks,<br>
{{ $organisationName }}
</x-mail::message>
