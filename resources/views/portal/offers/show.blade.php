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
                <a href="{{ $letterUrl }}" class="mt-5 inline-block rounded-lg border border-line px-4 py-2 text-sm font-semibold hover:bg-surface-muted">Download the offer letter (PDF)</a>
            @else
                <p class="mt-5 text-sm text-ink-muted">Your offer letter is not ready to download yet. Please open this page again in a few minutes, or ask your recruiter for it.</p>
            @endif
        </x-portal.card>
    @endif

    @if ($blocker !== null)
        <x-portal.card :title="$accepted ? 'Offer accepted' : 'Nothing to answer'">
            <p class="text-sm">{{ $blocker }}@if ($accepted && $offer->accepted_at) {{ filled($offer->candidateApplication->candidate->email) ? 'Next, we email you a link to fill in your joining details and upload your documents.' : 'Your recruiter will contact you about joining.' }}@endif</p>
        </x-portal.card>
    @elseif ($answerUrl === null)
        <x-portal.card title="Your answer" :description="'Please read the offer letter first. Before you accept or decline, we make sure that it is you: we email a code to '.$maskedEmail.'.'">
            <form method="POST" action="{{ $codeUrl }}">
                @csrf
                <button type="submit" class="{{ session('codeSent') ? 'rounded-lg border border-line px-4 py-2 text-sm font-semibold hover:bg-surface-muted' : 'rounded-lg bg-brand px-5 py-2.5 text-sm font-semibold text-brand-ink hover:opacity-90' }}">{{ session('codeSent') ? 'Email me a new code' : 'Email me the code' }}</button>
            </form>

            <form method="POST" action="{{ $checkCodeUrl }}" class="mt-6 flex flex-col gap-4 border-t border-line pt-4">
                @csrf
                <label class="flex flex-col gap-1 text-sm font-medium">
                    6-digit code from the email
                    <input type="text" name="code" inputmode="numeric" maxlength="12" autocomplete="one-time-code" required class="@include('portal.partials.input-class')">
                </label>
                <button type="submit" class="self-start rounded-lg bg-brand px-5 py-2.5 text-sm font-semibold text-brand-ink hover:opacity-90">Continue</button>
            </form>

            <p class="mt-4 text-xs text-ink-muted">Not your email address? Please contact your recruiter.</p>
        </x-portal.card>
    @else
        <x-portal.card title="Your answer" description="Please read the offer letter first. Your answer is final: to change it later, contact your recruiter.">
            <form method="POST" action="{{ $answerUrl }}" class="flex flex-col gap-4">
                @csrf
                <input type="hidden" name="answer" value="accept">
                <label class="flex items-start gap-3 text-sm">
                    <input type="checkbox" name="agree" value="1" required class="mt-0.5 size-4">
                    <span>I have read the offer and I accept it.</span>
                </label>
                <button type="submit" class="self-start rounded-lg bg-brand px-5 py-2.5 text-sm font-semibold text-brand-ink hover:opacity-90">Accept the offer</button>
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
    @endif
</x-portal.layout>
