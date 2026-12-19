<x-portal.layout title="Form received" section="Information form" :home="url()->current()">
    <x-portal.card>
        <div class="flex flex-col items-center gap-3 py-6 text-center">
            <span class="inline-flex size-14 items-center justify-center rounded-full bg-success-soft text-3xl text-success" aria-hidden="true">&check;</span>
            <h1 class="text-2xl font-semibold">{{ $already ? 'You have already sent this form' : 'Thank you' }}</h1>
            <p class="text-base text-ink-muted">
                {{ $form->recruiter->fullName() }} has {{ $already ? '' : 'received ' }}your details{{ $already ? '. If something has to change, please tell them.' : ' and will contact you about the next step. You can close this page.' }}
            </p>
        </div>
    </x-portal.card>
</x-portal.layout>
