<x-portal.layout title="Your offer" section="Your offer" :home="url()->full()">
    @php($accepted = $offer->status === \App\Enums\OfferStatus::Accepted)

    @if ($accepted || $offer->status === \App\Enums\OfferStatus::Released)
        <div>
            <h1 class="text-2xl font-semibold">{{ $position }}</h1>
            <p class="text-sm text-ink-muted">Offer to {{ $offer->candidateApplication->candidate->full_name }} · Ref {{ $offer->offer_code }}</p>
        </div>

        <x-portal.card title="Your offer">
            <dl class="grid grid-cols-1 gap-4 text-sm sm:grid-cols-2">
                @if ($offer->location)
                    <div><dt class="text-ink-muted">Location</dt><dd class="font-medium">{{ $offer->location->name }}</dd></div>
                @endif
                <div><dt class="text-ink-muted">Salary per year (CTC)</dt><dd class="font-medium">{{ \App\Services\ClientCurrency::format($offer->offered_ctc) }}</dd></div>
                @if ($offer->expected_joining_date)
                    <div><dt class="text-ink-muted">Joining date</dt><dd class="font-medium">{{ $offer->expected_joining_date->format('j F Y') }}</dd></div>
                @endif
                @if ($offer->offer_expiry && ! $accepted)
                    <div><dt class="text-ink-muted">Please answer by</dt><dd class="font-medium">{{ $offer->offer_expiry->format('j F Y') }}</dd></div>
                @endif
            </dl>

            @if ($letterUrl)
                <a href="{{ $letterUrl }}" target="_blank" rel="noopener" data-open-letter class="mt-5 inline-block rounded-lg border border-line px-4 py-2 text-sm font-semibold hover:bg-surface-muted">Open the offer letter (PDF)</a>
            @else
                <p class="mt-5 text-sm text-ink-muted">Your offer letter is not ready to download yet. Please open this page again in a few minutes, or ask your recruiter for it.</p>
            @endif
        </x-portal.card>
    @endif

    @if ($blocker !== null)
        <x-portal.card :title="$accepted ? 'Offer accepted' : 'Nothing to answer'">
            <p class="text-sm">{{ $blocker }}@if ($accepted && $offer->accepted_at) {{ filled($offer->candidateApplication->candidate->email) ? 'Next, we email you a link to fill in your joining details and upload your documents.' : 'Your recruiter will contact you about joining.' }}@endif</p>

            @if ($acceptance)
                <p class="mt-3 text-sm text-ink-muted">You signed it on {{ $acceptance->signOff()->date() }}.</p>

                @if ($signedLetterUrl)
                    <a href="{{ $signedLetterUrl }}" class="mt-4 inline-block rounded-lg bg-brand px-5 py-2.5 text-sm font-semibold text-brand-ink hover:opacity-90">Download your signed offer letter (PDF)</a>
                @elseif ($acceptance->signed_letter_status === \App\Models\OfferAcceptance::PENDING)
                    <p class="mt-3 text-sm">Your signed copy of the letter is being made. Please open this page again in a few minutes to download it.</p>
                @endif
            @endif
        </x-portal.card>
    @elseif ($answerUrl === null)
        <x-portal.card title="Your answer" :description="'Please read the offer letter first. '.($emailsCode ? 'Before you accept or decline, we make sure that it is you: we email a code to '.$maskedEmail.'.' : 'Before you accept or decline, get a code and enter it below.')">
            <form method="POST" action="{{ $codeUrl }}">
                @csrf
                <button type="submit" class="{{ session('codeSent') ? 'rounded-lg border border-line px-4 py-2 text-sm font-semibold hover:bg-surface-muted' : 'rounded-lg bg-brand px-5 py-2.5 text-sm font-semibold text-brand-ink hover:opacity-90' }}">{{ $emailsCode ? (session('codeSent') ? 'Email me a new code' : 'Email me the code') : (session('codeSent') ? 'Get a new code' : 'Get the code') }}</button>
            </form>

            @if (session('codeOnPage'))
                <div role="status" class="mt-6 rounded-lg border border-line bg-surface-muted px-4 py-3 text-sm">
                    <p>Your code is <strong class="text-lg tracking-widest">{{ session('codeOnPage') }}</strong></p>
                    <p class="mt-1 text-ink-muted">It is filled in below and works for {{ config('portal.step_up.code_ttl_minutes') }} minutes. Press Continue.</p>
                </div>
            @endif

            <form method="POST" action="{{ $checkCodeUrl }}" class="mt-6 flex flex-col gap-4 border-t border-line pt-4">
                @csrf
                <label class="flex flex-col gap-1 text-sm font-medium">
                    {{ $emailsCode ? '6-digit code from the email' : '6-digit code' }}
                    <input type="text" name="code" inputmode="numeric" maxlength="12" autocomplete="one-time-code" value="{{ session('codeOnPage') }}" required class="@include('portal.partials.input-class')">
                </label>
                <button type="submit" class="self-start rounded-lg bg-brand px-5 py-2.5 text-sm font-semibold text-brand-ink hover:opacity-90">Continue</button>
            </form>

            @if ($emailsCode)
                <p class="mt-4 text-xs text-ink-muted">Not your email address? Please contact your recruiter.</p>
            @endif
        </x-portal.card>
    @else
        <x-portal.card title="Accept and sign" description="Your answer is final: to change it later, contact your recruiter.">
            <form method="POST" action="{{ $answerUrl }}" id="offer-signing" data-read="{{ $hasReadLetter ? 'yes' : 'no' }}" class="flex flex-col gap-5">
                @csrf
                <input type="hidden" name="answer" value="accept">
                <input type="hidden" name="signature" data-signature-value>

                <ol class="flex flex-col gap-5 text-sm">
                    <li class="flex flex-col gap-1">
                        <span class="font-medium">1. Read the offer letter</span>
                        <span data-read-note class="text-ink-muted">{{ $hasReadLetter ? 'You have opened the letter. Read it to the end before you sign.' : 'Open the offer letter above and read it to the end.' }}</span>
                    </li>
                    <li class="flex flex-col gap-2">
                        <span class="font-medium">2. Agree to its terms</span>
                        <label class="flex items-start gap-3">
                            <input type="checkbox" name="agree" value="1" required data-consent class="mt-0.5 size-5 shrink-0 accent-brand">
                            <span>{{ $consent }}</span>
                        </label>
                        <p data-consent-problem role="alert" class="text-sm text-danger empty:hidden"></p>
                    </li>
                    <li data-signing class="flex flex-col gap-2">
                        <span class="font-medium">3. Sign</span>
                        <p class="text-ink-muted">Sign in the box with your finger or mouse. Your signature goes into your place to sign in the letter.</p>
                        <canvas data-signature role="img" aria-label="Box to sign in with your finger or mouse" class="h-44 w-full touch-none rounded-lg border-2 border-dashed border-line bg-white"></canvas>
                        <button type="button" data-clear class="self-start px-1 py-1 text-sm font-medium text-brand underline">Clear and sign again</button>
                        <p data-problem role="alert" class="text-sm text-danger empty:hidden"></p>
                    </li>
                </ol>

                <button type="submit" data-submit class="self-start rounded-lg bg-brand px-5 py-2.5 text-sm font-semibold text-brand-ink hover:opacity-90">Sign and accept the offer</button>
            </form>

            <details class="mt-6 border-t border-line pt-4">
                <summary class="cursor-pointer text-sm font-medium text-ink-muted">I do not want to accept this offer</summary>
                <form method="POST" action="{{ $answerUrl }}" class="mt-3 flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="answer" value="decline">
                    <label class="flex flex-col gap-1 text-sm font-medium">
                        Why? (optional)
                        <textarea name="comment" rows="2" maxlength="500" class="@include('portal.partials.input-class')">{{ old('comment') }}</textarea>
                    </label>
                    <button type="submit" class="self-start rounded-lg border border-line px-5 py-2.5 text-sm font-semibold text-danger hover:bg-surface-muted">Decline the offer</button>
                </form>
            </details>
        </x-portal.card>
        @vite(['resources/js/offer-signature.js'])
    @endif
</x-portal.layout>
