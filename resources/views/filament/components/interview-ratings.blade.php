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
                @include('filament.components.interview-feedback-entry', ['feedback' => $feedback, 'interview' => $round->interview, 'heading' => $round->label()])
            @endforeach
        @endforeach
    @endif
</div>
