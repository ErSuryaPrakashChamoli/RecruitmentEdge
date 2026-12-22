{{--
    One application on the candidate page: position and stage, the next step, then its follow-ups, interviews, offer and
    joining, each with the actions that apply to it now.
--}}
<section id="application-{{ $application->id }}" class="re-work" aria-label="Application {{ $application->application_code }}">
    <header class="re-work-head">
        <div class="min-w-0">
            <h3 class="re-work-title">
                {{ $application->requisition?->designation?->name ?? $application->requisition?->code ?? 'Position' }}
                <x-filament::badge :color="$application->status->color()" size="sm">{{ $application->status->label() }}</x-filament::badge>
                @if ($application->priority)
                    <x-filament::badge :color="$application->priority->color()" size="sm">{{ $application->priority->label() }} priority</x-filament::badge>
                @endif
            </h3>
            <p class="re-work-meta">
                {{ collect([
                    $application->requisition?->department?->name,
                    $application->requisition?->location?->name,
                    $application->requisition?->code,
                    $application->application_code,
                    'Recruiter: '.($application->recruiter?->fullName() ?? '—'),
                ])->filter()->implode(' · ') }}
                · <a href="{{ \App\Filament\Resources\CandidateApplications\CandidateApplicationResource::getUrl('view', ['record' => $application]) }}" class="re-work-link">Full history</a>
            </p>
        </div>
        <div class="re-work-actions">
            @foreach ($this->applicationButtons() as $button)
                {{ $button }}
            @endforeach
        </div>
    </header>

    <div class="re-work-journey">
        @include('filament.components.stage-stepper', ['steps' => $this->journey(), 'compact' => true])
    </div>

    @php
        $reason = $application->rejectionReason?->name ?? $application->dropoutReason?->name;
        $followupAction = $this->followupAction();
        $followups = $this->followups();
        $interviews = $this->interviews();
        $ratings = $this->ratings();
        $offer = $this->offer();
        $joining = $this->joining();
    @endphp

    @if ($application->next_followup_at || $followups->isNotEmpty() || $interviews->isNotEmpty() || $offer || $joining || ($reason && $application->status !== \App\Enums\ApplicationStatus::Active))
        <ul class="re-work-rows" role="list">
            @if ($reason && $application->status !== \App\Enums\ApplicationStatus::Active)
                <li class="re-work-row">
                    <span class="re-work-kind">Reason</span>
                    <p class="re-work-text">{{ $reason }}</p>
                </li>
            @endif

            @if ($application->next_followup_at)
                <li class="re-work-row">
                    <span class="re-work-kind">Next step</span>
                    <p class="re-work-text">Follow up on {{ $application->next_followup_at->format('d M Y') }} <span class="re-work-soft">({{ $application->next_followup_at->diffForHumans() }})</span></p>
                    <div class="re-work-row-actions">
                        @if ($followupAction)
                            {{ $followupAction->link()->label('Change')->size('sm') }}
                        @endif
                    </div>
                </li>
            @endif

            @foreach ($followups as $followup)
                <li class="re-work-row" wire:key="followup-{{ $followup->id }}">
                    <span class="re-work-kind">Follow-up</span>
                    <p class="re-work-text">
                        {{ $followup->followup_type->label() }} · {{ $followup->followup_date->format('d M Y, h:i A') }}
                        @if ($followup->isOverdue())
                            <x-filament::badge color="danger" size="sm">Overdue</x-filament::badge>
                        @endif
                        @if ($followup->remarks)
                            <span class="re-work-soft">{{ \Illuminate\Support\Str::limit($followup->remarks, 90) }}</span>
                        @endif
                    </p>
                    <div class="re-work-row-actions">
                        @foreach ($this->rowActions('followup', $followup) as $rowAction)
                            {{ $rowAction }}
                        @endforeach
                    </div>
                </li>
            @endforeach

            @foreach ($interviews as $interview)
                <li class="re-work-row" wire:key="interview-{{ $interview->id }}">
                    <span class="re-work-kind">Interview</span>
                    <p class="re-work-text">
                        {{ \App\Enums\InterviewRoundNumber::tryFrom($interview->round_number)?->label() ?? 'Round '.$interview->round_number }}
                        · {{ $interview->scheduled_at?->format('d M Y, h:i A') ?? 'No time set' }}
                        · {{ $interview->interviewer?->fullName() ?? 'No interviewer' }}
                        <x-filament::badge :color="$interview->status->color()" size="sm">{{ $interview->status->label() }}</x-filament::badge>
                        @if ($interview->result)
                            <x-filament::badge :color="$interview->result->color()" size="sm">{{ $interview->result->label() }}</x-filament::badge>
                        @endif
                    </p>
                    <div class="re-work-row-actions">
                        @foreach ($this->rowActions('interview', $interview) as $rowAction)
                            {{ $rowAction }}
                        @endforeach
                    </div>
                </li>
            @endforeach

            @if ($ratings)
                <li class="re-work-row">
                    <span class="re-work-kind">Ratings</span>
                    <p class="re-work-text">
                        {{ \App\Services\InterviewRatings\InterviewRatingSummary::format($ratings->percent()) }} over {{ trans_choice('{1} :count round|[2,*] :count rounds', $ratings->rounds->count()) }}
                        @if ($ratings->passPercent > 0)
                            <x-filament::badge :color="\App\Filament\Support\InterviewRatings::verdict($ratings)['color']" size="sm">Pass mark {{ $ratings->passPercent }}%</x-filament::badge>
                        @endif
                        @if ($ratings->shortfall())
                            <span class="re-work-soft">{{ $ratings->permissionNote() ?? $ratings->shortfall() }}</span>
                        @endif
                    </p>
                    <div class="re-work-row-actions">
                        @foreach ($this->ratingsActions() as $ratingsAction)
                            {{ $ratingsAction }}
                        @endforeach
                    </div>
                </li>
            @endif

            @if ($offer)
                <li class="re-work-row" wire:key="offer-{{ $offer->id }}">
                    <span class="re-work-kind">Offer</span>
                    <p class="re-work-text">
                        {{ $offer->offer_code }}
                        @can('compensation.view')
                            @if ($offer->offered_ctc)
                                · {{ \App\Services\ClientCurrency::format((float) $offer->offered_ctc, 0) }} a year
                            @endif
                        @endcan
                        @if ($offer->expected_joining_date)
                            · joining {{ $offer->expected_joining_date->format('d M Y') }}
                        @endif
                        <x-filament::badge :color="$offer->status->color()" size="sm">{{ $offer->status->label() }}</x-filament::badge>
                    </p>
                    <div class="re-work-row-actions">
                        @foreach ($this->rowActions('offer', $offer) as $rowAction)
                            {{ $rowAction }}
                        @endforeach
                    </div>
                </li>
            @endif

            @if ($joining)
                <li class="re-work-row" wire:key="joining-{{ $joining->id }}">
                    <span class="re-work-kind">Joining</span>
                    <p class="re-work-text">
                        @if ($joining->actual_doj)
                            Joined on {{ $joining->actual_doj->format('d M Y') }}
                        @elseif ($joining->expected_doj)
                            Expected on {{ $joining->expected_doj->format('d M Y') }}
                        @else
                            No joining date yet
                        @endif
                        <x-filament::badge :color="$joining->status->color()" size="sm">{{ $joining->status->label() }}</x-filament::badge>
                        @if (($documentation = $joining->documentationStatus()) !== null)
                            <x-filament::badge :color="$documentation->color()" size="sm">Documentation: {{ $documentation->label() }}</x-filament::badge>
                        @endif
                    </p>
                    <div class="re-work-row-actions">
                        @foreach ($this->rowActions('joining', $joining) as $rowAction)
                            {{ $rowAction }}
                        @endforeach
                    </div>
                </li>
            @endif
        </ul>
    @endif

    <x-filament-actions::modals />
</section>
