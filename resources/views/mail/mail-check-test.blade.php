<x-mail::message>
# Your email settings work

This is a test email from {{ config('app.name') }}. It reached you, so the application can send email.

- Sent through: {{ $server }}
- Sent by: {{ $sender }}
- Sent at: {{ $sentAt }}

Nothing needs to be done. You can delete this email.

{{ config('app.name') }}
</x-mail::message>
