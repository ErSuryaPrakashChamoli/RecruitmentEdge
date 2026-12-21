{{--
    All interview rounds of one application: what each was rated on, by whom, and how the rounds add up to the final
    rating. $summary: App\Services\InterviewRatings\InterviewRatingSummary
--}}
@php
    $format = \App\Services\InterviewRatings\InterviewRatingSummary::format(...);
    $verdict = \App\Filament\Support\InterviewRatings::verdict($summary);
@endphp

<div class="re-sheet">
    @if ($summary->rounds->isEmpty())
        <p class="re-work-soft">No interview round has been rated yet.</p>
    @else
        <dl class="re-sheet-facts">
            <div>
                <dt>Final rating so far</dt>
                <dd>{{ $format($summary->percent()) }}</dd>
            </div>
            <div>
                <dt>Pass mark</dt>
                <dd>{{ $summary->passPercent > 0 ? $summary->passPercent.'%' : 'Not set' }}</dd>
            </div>
            <div>
                <dt>Result</dt>
                <dd>
                    <x-filament::badge :color="$verdict['color']" size="sm">{{ $verdict['label'] }}</x-filament::badge>
                </dd>
            </div>
        </dl>

        @if ($summary->shortfall())
            <p>{{ $summary->shortfall() }} {{ $summary->permissionNote() }}</p>
        @endif

        <section>
            <h4>How the rounds add up</h4>
            <div class="re-sheet-scroll">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">Round</th>
                            <th scope="col">Round rating</th>
                            <th scope="col">Share of final rating</th>
                            <th scope="col">Adds</th>
                        </tr>
                    </thead>
                    <tbody class="tabular-nums">
                        @foreach ($summary->rounds as $round)
                            <tr>
                                <td>{{ $round->label() }}</td>
                                <td>
                                    {{ $format($round->percent) }}
                                    @if ($round->passPercent !== null)
                                        <span class="re-work-soft">(minimum {{ $round->passPercent }}%)</span>
                                    @endif
                                </td>
                                <td>{{ $format($round->share) }}</td>
                                <td>{{ $format($round->points()) }}</td>
                            </tr>
                        @endforeach
                        <tr class="font-semibold">
                            <td colspan="3">Final rating so far</td>
                            <td>{{ $format($summary->percent()) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        @foreach ($summary->rounds as $round)
            @foreach ($round->interview->feedback as $feedback)
                <section>
                    <h4>{{ $round->label() }}</h4>
                    <p class="re-work-soft">
                        {{ collect([
                            $feedback->interviewer?->fullName(),
                            $round->interview->scheduled_at?->format('d M Y'),
                            $feedback->recommendation?->label(),
                        ])->filter()->implode(' · ') }}
                    </p>

                    @if ($feedback->proposedPay() !== null && auth()->user()?->can('viewProposedPay', $round->interview))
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
            @endforeach
        @endforeach
    @endif
</div>
