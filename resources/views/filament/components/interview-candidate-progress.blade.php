{{--
    Where the candidate of an interview is now (owner, 2026-12-22): the hiring stages, every step the recruiter has taken, the
    offer and the joining, so the interviewer can follow the candidate after their round. Never the salary offered: no amount
    of the offer is passed to this view.
    $application: App\Models\CandidateApplication, $steps: CandidateApplicationsTable::stageJourney(),
    $history: Collection of App\Models\CandidateStageHistory, the newest first, $offer: ?App\Models\Offer,
    $joining: ?App\Models\CandidateJoining, $timezone: string.
--}}
@php
    $reason = $application->rejectionReason?->name ?? $application->dropoutReason?->name;
@endphp

<div class="re-sheet">
    @include('filament.components.stage-stepper', ['steps' => $steps, 'compact' => true])

    <dl class="re-sheet-facts">
        <div>
            <dt>Application</dt>
            <dd>
                <x-filament::badge :color="$application->status->color()" size="sm">{{ $application->status->label() }}</x-filament::badge>
                @if ($reason && $application->status !== \App\Enums\ApplicationStatus::Active)
                    {{ $reason }}
                @endif
            </dd>
        </div>
        <div>
            <dt>Offer</dt>
            <dd>
                @if ($offer)
                    <x-filament::badge :color="$offer->status->color()" size="sm">{{ $offer->status->label() }}</x-filament::badge>
                    {{ collect([
                        $offer->offer_date ? 'made on '.$offer->offer_date->format('j M Y') : null,
                        $offer->accepted_at ? 'accepted on '.$offer->accepted_at->setTimezone($timezone)->format('j M Y') : null,
                    ])->filter()->implode(', ') }}
                @else
                    Not made yet
                @endif
            </dd>
        </div>
        <div>
            <dt>Joining</dt>
            <dd>
                @if ($joining?->actual_doj)
                    Joined on {{ $joining->actual_doj->format('j M Y') }}
                @elseif ($joining?->expected_doj ?? $offer?->expected_joining_date)
                    Expected on {{ ($joining?->expected_doj ?? $offer->expected_joining_date)->format('j M Y') }}
                @else
                    No joining date yet
                @endif
                @if ($joining)
                    <x-filament::badge :color="$joining->status->color()" size="sm">{{ $joining->status->label() }}</x-filament::badge>
                @endif
            </dd>
        </div>
    </dl>

    @if ($history->isNotEmpty())
        <h4>Steps so far</h4>
        <div class="re-sheet-scroll">
            <table>
                <thead>
                    <tr>
                        <th scope="col">When</th>
                        <th scope="col">Step</th>
                        <th scope="col">By</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($history as $step)
                        <tr>
                            <td class="tabular-nums">{{ $step->created_at->setTimezone($timezone)->format('j M Y, g:i a') }}</td>
                            <td>{{ $step->event === null || $step->event->isStageEntry() ? $step->newStageLabel() : $step->event->label() }}</td>
                            <td>{{ $step->changedBy?->fullName() ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
