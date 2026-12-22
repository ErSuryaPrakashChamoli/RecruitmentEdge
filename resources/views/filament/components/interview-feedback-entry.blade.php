{{--
    One interviewer's feedback on one interview: who gave it and when, their recommendation, the factor ratings and how they
    add up, and what they wrote. In the review of all rounds and in the feedback of earlier rounds on an interview's page.
    $feedback: App\Models\InterviewFeedback, $interview: App\Models\Interview it belongs to, $heading: string.
    The proposed pay is shown only to whoever may see it for that interview (InterviewPolicy::viewProposedPay()).
--}}
@php
    $format = \App\Services\InterviewRatings\InterviewRatingSummary::format(...);
@endphp

<section>
    <h4>{{ $heading }}</h4>
    <p class="re-work-soft">
        {{ collect([
            $feedback->interviewer?->fullName(),
            $interview->scheduled_at?->format('d M Y'),
            $feedback->recommendation?->label(),
        ])->filter()->implode(' · ') }}
    </p>

    @if ($feedback->proposedPay() !== null && auth()->user()?->can('viewProposedPay', $interview))
        <p class="mt-2">
            <strong>Proposed net pay: {{ $feedback->proposedPay() }}</strong>
            <span class="re-work-soft">(in hand, the interviewer's suggestion for reference only)</span>
        </p>
    @endif

    @if ($feedback->factorRatings()->isNotEmpty())
        <div class="re-sheet-scroll mt-2">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Factor</th>
                        <th scope="col">Weightage</th>
                        <th scope="col">Rating</th>
                        <th scope="col">Adds</th>
                    </tr>
                </thead>
                <tbody class="tabular-nums">
                    @foreach ($feedback->factorRatings() as $factor)
                        <tr>
                            <td>{{ $factor['name'] }}</td>
                            <td>{{ $factor['weight'] }}%</td>
                            <td>{{ $factor['label'] }}</td>
                            <td>{{ $format($factor['points']) }}</td>
                        </tr>
                    @endforeach
                    <tr class="font-semibold">
                        <td colspan="3">Round rating</td>
                        <td>{{ $format((float) $feedback->score_percent) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    @elseif ($feedback->score_percent !== null)
        <p>Rated {{ $format((float) $feedback->score_percent) }} overall, before ratings were given factor by factor.</p>
    @endif

    @if (filled($feedback->feedback))
        <p class="mt-2 whitespace-pre-line">{{ $feedback->feedback }}</p>
    @endif
</section>
