<?php

namespace App\Filament\Resources\Interviews\Schemas;

use App\Enums\ApplicationStatus;
use App\Enums\InterviewMode;
use App\Enums\InterviewRoundNumber;
use App\Enums\MeetingProvider;
use App\Filament\Resources\CandidateApplications\Schemas\ApplicationPicker;
use App\Filament\Resources\InformationSheets\Actions\FormBeforeInterview;
use App\Filament\Support\InterviewRatings;
use App\Filament\Support\OpeningPlaces;
use App\Models\CandidateApplication;
use App\Models\Interview;
use App\Models\Interviewer;
use App\Models\InterviewScorecard;
use App\Models\User;
use App\Services\HierarchyService;
use App\Services\InformationSheets\InformationFormGate;
use App\Services\InterviewService;
use App\Services\Openings\RequisitionOpenings;
use App\Services\StageTransitionService;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class InterviewForm
{
    /** The venue an in-person interview starts with; the user can type a fuller address over it. */
    public const string DEFAULT_VENUE = 'Office';

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                self::applicationSelect(),
                self::informationFormNotice(),
                ...self::schedulingFields(),
            ]);
    }

    /**
     * The fields every "schedule an interview" surface shares (create page, Candidate 360, the
     * application's Interviews tab, the Interview Calendar) — all of which hand the resulting data
     * to InterviewService::schedule().
     *
     * @param  CandidateApplication|null  $application  When known, the round number defaults to the round chosen for the candidate, else the next one,
     *                                                  and only the rounds that may come next are offered (else those of the application picked above).
     * @param  bool  $roundNotice  Whether to say above the fields that the rating stands in the way of the next round; a form that
     *                             says it itself leaves it out.
     * @return array<int, Component>
     */
    public static function schedulingFields(?CandidateApplication $application = null, bool $roundNotice = true): array
    {
        return [
            ...($application !== null && $roundNotice ? [InterviewRatings::nextRoundNotice($application, app(InterviewService::class)->nextRoundNumber($application))] : []),
            Select::make('round_number')
                ->options(fn (Get $get, ?string $operation): array => self::roundOptions(in_array($operation, ['edit', 'view'], true) ? null : $application ?? self::pickedApplication($get)))
                ->default(fn (): ?int => $application !== null
                    ? InterviewRoundNumber::tryFrom(app(InterviewService::class)->nextRoundNumber($application))?->value
                    : null)
                ->placeholder('Next round')
                ->helperText('Leave blank for the next round. The rounds go in turn, and the Final can follow any of them.')
                ->required(fn (?string $operation): bool => $operation === 'edit')
                ->disabled(fn (?string $operation): bool => $operation === 'edit'),
            Select::make('scorecard_id')
                ->label('Round type')
                // Like the interviewer below: only the interview's own pages keep one that is no longer in use.
                ->options(fn (?Model $record, ?string $operation): array => InterviewScorecard::options(self::ownInterview($record, $operation)?->scorecard_id))
                ->placeholder(fn (?Model $record, ?string $operation): string => self::ownInterview($record, $operation)->round_name ?? InterviewScorecard::fallback()->name)
                ->helperText('Decides what the interviewer rates. Set up under Templates & Setup → Interview Ratings.')
                ->disabled(fn (?Model $record, ?string $operation): bool => (bool) self::ownInterview($record, $operation)?->feedback()->exists()),
            Select::make('interviewer_id')
                ->label('Interviewer')
                // Only the interview's own pages keep a since-removed interviewer selectable; a new round needs an active one.
                ->options(fn (?Model $record, ?string $operation): array => Interviewer::selectOptions(self::ownInterview($record, $operation)?->interviewer_id))
                ->helperText(fn (?string $operation): string => $operation === 'edit'
                    ? 'Use "Reschedule" to change the interviewer or time — the candidate and calendar are updated.'
                    : 'Only employees on the interviewer list (Templates & Setup → Interviewers) are shown.')
                ->required()
                ->disabled(fn (?string $operation): bool => $operation === 'edit')
                ->searchable(),
            DateTimePicker::make('scheduled_at')
                ->required()
                ->disabled(fn (?string $operation): bool => $operation === 'edit'),
            Select::make('mode')
                ->options(collect(InterviewMode::cases())->mapWithKeys(fn (InterviewMode $m) => [$m->value => $m->label()]))
                ->live()
                ->afterStateUpdated(self::fillDefaultVenue(...))
                ->required(),
            TextInput::make('location')
                ->label('Venue / address')
                ->placeholder('For in-person interviews')
                ->helperText(fn (Get $get): ?string => self::modeOf($get('mode')) === InterviewMode::InPerson
                    ? 'Change this if the interview is elsewhere, or to add the address and floor.'
                    : null)
                ->required(fn (Get $get): bool => self::modeOf($get('mode')) === InterviewMode::InPerson)
                ->maxLength(255),
            TextInput::make('meeting_link')
                ->label('Meeting Link')
                ->url()
                ->maxLength(500),
            Select::make('meeting_provider')
                ->label('Create video meeting with')
                ->options(MeetingProvider::options())
                ->placeholder('No automatic meeting')
                ->helperText('Google Meet / Teams need the interviewer\'s connected calendar; Zoom needs the Zoom integration. Leave the link empty to have one created.'),
            Textarea::make('remarks')
                ->columnSpanFull(),
        ];
    }

    /**
     * The rounds that may be booked for this application next (StageTransitionService::roundsOnOffer()); every round while
     * none is known, as on an interview's own pages.
     *
     * @return array<int, string>
     */
    private static function roundOptions(?CandidateApplication $application): array
    {
        $rounds = $application !== null ? app(StageTransitionService::class)->roundsOnOffer($application) : InterviewRoundNumber::cases();

        return collect($rounds)->mapWithKeys(fn (InterviewRoundNumber $round): array => [$round->value => $round->label()])->all();
    }

    /**
     * The application picked in this form, within the person's reach, or null while none is.
     */
    private static function pickedApplication(Get $get): ?CandidateApplication
    {
        return blank($get('candidate_application_id')) ? null : ApplicationPicker::selectableApplications()->find($get('candidate_application_id'));
    }

    /**
     * Only an in-person interview gets the default venue: calendar invites show the venue ahead of
     * the meeting link, so it must not stay behind on a phone or video interview. A venue the user
     * typed is never touched.
     */
    private static function fillDefaultVenue(mixed $state, Get $get, Set $set): void
    {
        $isInPerson = self::modeOf($state) === InterviewMode::InPerson;

        if ($isInPerson && blank($get('location'))) {
            $set('location', self::DEFAULT_VENUE);
        } elseif (! $isInPerson && $get('location') === self::DEFAULT_VENUE) {
            $set('location', null);
        }
    }

    /**
     * The interview whose own edit or view page this is, or null when a new one is being scheduled.
     */
    private static function ownInterview(?Model $record, ?string $operation): ?Interview
    {
        return $record instanceof Interview && in_array($operation, ['edit', 'view'], true) ? $record : null;
    }

    private static function modeOf(mixed $mode): ?InterviewMode
    {
        return $mode instanceof InterviewMode ? $mode : InterviewMode::tryFrom((string) $mode);
    }

    /**
     * Hierarchy-scoped application picker (Section 27) used wherever an application has to be picked
     * before scheduling. Only Active applications are offered, since InterviewService::schedule()
     * refuses any other status.
     */
    public static function applicationSelect(): Select
    {
        return ApplicationPicker::make(modifyOptionsQueryUsing: fn (Builder $query): Builder => $query->where('status', ApplicationStatus::Active))
            ->required()
            ->live()
            // Not for an interviewer without access to the application: the page's heading says whom they interview.
            ->hidden(fn (?Model $record, ?string $operation): bool => $operation === 'view'
                && $record instanceof Interview
                && ! auth()->user()?->can('view', $record->candidateApplication))
            ->disabled(fn (?string $operation): bool => $operation === 'edit');
    }

    /**
     * Says at once when the picked candidate's first interview still waits for their information form, or every opening
     * of the requisition is already filled, before the rest is filled in for nothing.
     */
    public static function informationFormNotice(): Group
    {
        return Group::make(function (Get $get, ?string $operation): array {
            $application = in_array($operation, ['edit', 'view'], true) ? null : self::pickedApplication($get);

            if ($application === null) {
                return [];
            }

            if (($filled = app(RequisitionOpenings::class)->filledBlocker($application)) !== null) {
                return [OpeningPlaces::notice($application, $filled)];
            }

            return app(InformationFormGate::class)->isMissing($application) ? [FormBeforeInterview::notice($application)] : [];
        })->columnSpanFull();
    }

    /**
     * @param  Builder<CandidateApplication>  $query
     * @return Builder<CandidateApplication>
     */
    public static function scopeApplicationsToViewer(Builder $query): Builder
    {
        /** @var User|null $user */
        $user = Filament::auth()->user();

        $visibleIds = $user !== null ? app(HierarchyService::class)->visibleEmployeeIdsFor($user) : collect();

        return $query->when($visibleIds !== null, fn (Builder $q) => $q->whereIn('recruiter_id', $visibleIds));
    }
}
