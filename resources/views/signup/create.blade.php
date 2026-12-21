<x-portal.layout title="Start your free trial" section="Sign up" :home="url('/')">
    <div class="mx-auto flex w-full max-w-md flex-col gap-6">
        <x-portal.card title="Start your free trial" :description="'Try '.\App\Services\Branding::platformName().' free for '.$trialDays.' days. No card needed.'">
            <form method="POST" action="{{ route('signup.store') }}" class="flex flex-col gap-4">
                @csrf
                <label class="flex flex-col gap-1 text-sm font-medium">
                    Company name
                    <input type="text" name="company" value="{{ old('company') }}" required maxlength="120" autocomplete="organization" class="@include('portal.partials.input-class')">
                </label>
                <label class="flex flex-col gap-1 text-sm font-medium">
                    Workspace address
                    <input type="text" name="slug" value="{{ old('slug') }}" maxlength="63" pattern="[a-z0-9][a-z0-9-]{1,61}[a-z0-9]" placeholder="your-company" class="@include('portal.partials.input-class')">
                    <span class="text-xs font-normal text-ink-muted">Lower-case letters, digits and hyphens. Your careers page will be {{ url('/careers') }}/<em>address</em>. Leave empty to use your company name.</span>
                </label>
                <label class="flex flex-col gap-1 text-sm font-medium">
                    Country
                    <select name="country" required autocomplete="country" class="@include('portal.partials.input-class')">
                        <option value="">Choose</option>
                        @foreach ($countries as $code => $country)
                            <option value="{{ $code }}" @selected(old('country') === $code)>{{ $country }}</option>
                        @endforeach
                    </select>
                    <span class="text-xs font-normal text-ink-muted">Where you hire. It sets your currency, time zone and phone numbers.</span>
                </label>
                <label class="flex flex-col gap-1 text-sm font-medium">
                    Your name
                    <input type="text" name="name" value="{{ old('name') }}" required maxlength="255" autocomplete="name" autocapitalize="words" class="@include('portal.partials.input-class')">
                </label>
                <label class="flex flex-col gap-1 text-sm font-medium">
                    Work email
                    <input type="email" name="email" value="{{ old('email') }}" required maxlength="255" autocomplete="email" class="@include('portal.partials.input-class')">
                    <span class="text-xs font-normal text-ink-muted">We'll email you a link to set your password and open your workspace.</span>
                </label>
                <div class="hidden" aria-hidden="true">
                    <label>Website <input type="text" name="website" value="" tabindex="-1" autocomplete="off"></label>
                </div>
                @if (filled($termsUrl))
                    <label class="flex items-start gap-2 text-sm">
                        <input type="checkbox" name="terms" value="1" required @checked(old('terms')) class="mt-0.5">
                        <span>I accept the <a href="{{ $termsUrl }}" target="_blank" rel="noopener" class="font-medium text-brand underline">terms of service</a>.</span>
                    </label>
                @endif
                <button type="submit" class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-brand-ink hover:opacity-90">Create my workspace</button>
            </form>
        </x-portal.card>

        <p class="text-center text-sm text-ink-muted">Already have an account? <a href="{{ route('filament.admin.auth.login') }}" class="font-medium text-brand underline">Sign in</a></p>
    </div>
</x-portal.layout>
