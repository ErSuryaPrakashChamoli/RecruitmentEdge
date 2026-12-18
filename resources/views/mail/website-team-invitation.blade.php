<x-mail::message>
# Join the {{ \App\Services\Branding::platformName() }} website team

Hi {{ $memberName }}, you have been added to the website team as **{{ $roleLabel }}**.

Choose a password to open the Website studio, where you edit the website's pages, blog posts, SEO and marketing settings.

<x-mail::button :url="$url">
Choose your password
</x-mail::button>

The link works for {{ $hours }} hours. After that, ask for a new invitation. For your security you may also be asked to set up an authenticator app the first time you sign in.

If you weren't expecting this, you can ignore this email.

Thanks,<br>
{{ \App\Services\Branding::platformName() }}
</x-mail::message>
