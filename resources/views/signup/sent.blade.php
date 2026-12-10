<x-portal.layout title="Check your email" section="Sign up" :home="url('/')">
    <div class="mx-auto flex w-full max-w-md flex-col gap-6">
        <x-portal.card title="Check your email">
            <div class="flex flex-col gap-3 text-sm text-ink-muted">
                <p>
                    We've sent an invitation to
                    @if (filled($email))
                        <strong class="text-ink">{{ $email }}</strong>.
                    @else
                        the address you gave us.
                    @endif
                    Open the link in it to set your password and sign in to your new workspace.
                </p>
                <p>Didn't get it? Check your spam folder. The link is valid for a limited time.</p>
            </div>
        </x-portal.card>
    </div>
</x-portal.layout>
