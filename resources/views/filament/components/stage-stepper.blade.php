{{--
    The hiring journey of one application as a stepper: done, current, the next step and what comes after.
    $steps: list<array{label: string, state: 'done'|'skipped'|'current'|'next'|'upcoming'}>
    'skipped' is an interview round the recruiter left out; several 'next' steps mean the recruiter chooses.
    $choose: true when the form below offers more than one way on, which may include a round that has no step of its own.
    $blocked: true while the next step waits for something (interview feedback); the dialog says what below the stepper.
    $compact: true where the stepper only shows the position (the candidate page), without the explanation below it.
--}}
@php
    $current = collect($steps)->firstWhere('state', 'current');
    $next = collect($steps)->where('state', 'next')->pluck('label');
@endphp

<div @class(['re-stepper', 're-stepper-compact' => $compact ?? false]) role="group" aria-label="Hiring stages">
    <ol class="re-stepper-track" @if ($compact ?? false) x-data x-init="$nextTick(() => $el.scrollLeft = ($el.querySelector('[aria-current]')?.offsetLeft ?? 0) - $el.offsetLeft - 120)" @endif>
        @foreach ($steps as $step)
            <li @class([
                're-stepper-step',
                're-stepper-step-done' => $step['state'] === 'done',
                're-stepper-step-current' => $step['state'] === 'current',
                're-stepper-step-next' => $step['state'] === 'next',
            ]) @if ($step['state'] === 'current') aria-current="step" @endif>
                <span class="re-stepper-dot" aria-hidden="true">
                    @if ($step['state'] === 'done')
                        <svg viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 0 1 0 1.4l-7.5 7.5a1 1 0 0 1-1.4 0L3.3 9.7a1 1 0 1 1 1.4-1.4l3.8 3.8 6.8-6.8a1 1 0 0 1 1.4 0Z" clip-rule="evenodd"/></svg>
                    @elseif ($step['state'] === 'skipped')
                        –
                    @else
                        {{ $loop->iteration }}
                    @endif
                </span>
                <span class="re-stepper-label">{{ $step['label'] }}{{ $step['state'] === 'skipped' ? ' (not held)' : '' }}</span>
            </li>
        @endforeach
    </ol>

    @unless ($compact ?? false)
    <p class="re-stepper-hint">
        @if ($next->isNotEmpty() && ($blocked ?? false))
            Now at <strong>{{ $current['label'] ?? '—' }}</strong>. <strong>{{ $next->implode(' or ') }}</strong> unlocks once the
            interview feedback is submitted.
        @elseif ($choose ?? $next->count() > 1)
            Now at <strong>{{ $current['label'] ?? '—' }}</strong>. Choose below what comes next.
        @elseif ($next->isNotEmpty())
            Now at <strong>{{ $current['label'] ?? '—' }}</strong>. Candidates move one stage at a time — next is
            <strong>{{ $next->implode(' or ') }}</strong>. Save this move to unlock the stage after it.
        @else
            <strong>{{ $current['label'] ?? 'This stage' }}</strong> is the last stage of this journey.
        @endif
    </p>
    @endunless
</div>
