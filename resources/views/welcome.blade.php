<x-portal.layout section="Recruitment" :home="url('/')">
    <div class="mx-auto flex w-full max-w-xl flex-col items-center gap-6 py-10 text-center">
        <h1 class="text-3xl font-semibold tracking-tight">{{ \App\Services\Branding::platformName() }}</h1>
        <p class="text-ink-muted">Requisitions, candidates, interviews, offers and joining: one place for your whole hiring team.</p>

        <div class="flex flex-wrap items-center justify-center gap-3">
            <a href="{{ route('filament.admin.auth.login') }}" class="rounded-lg bg-brand px-5 py-2 text-sm font-semibold text-brand-ink hover:opacity-90">Sign in</a>
            @if (\App\Services\Platform\SelfServiceSignupService::isEnabled())
                <a href="{{ route('signup.create') }}" class="rounded-lg border border-line px-5 py-2 text-sm font-semibold hover:bg-surface-muted">Start a free trial</a>
            @endif
        </div>
    </div>
</x-portal.layout>
