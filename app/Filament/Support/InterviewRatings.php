<?php

namespace App\Filament\Support;

use App\Filament\Concerns\GuardsDomainExceptions;
use App\Models\CandidateApplication;
use App\Models\Interview;
use App\Models\InterviewFeedback;
use App\Services\InterviewRatings\InterviewRatingService;
use App\Services\InterviewRatings\InterviewRatingSummary;
use App\Services\StageTransitionService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Support\Enums\Width;

/**
 * Interview ratings as they are shown wherever a candidate is worked on: the review of all rounds, the notice that a
 * rating is too low to go ahead, and the permission to go ahead all the same.
 */
class InterviewRatings
{
    use GuardsDomainExceptions;

    /**
     * Every round's factors, weightage and ratings and how they add up. Works on an application or one of its interviews.
     */
    public static function action(): Action
    {
        return Action::make('viewRatings')
            ->label('Ratings')
            ->icon('heroicon-o-star')
            ->color('gray')
            ->visible(fn (CandidateApplication|Interview $record): bool => self::canView(self::applicationOf($record)))
            ->slideOver()
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalHeading(fn (CandidateApplication|Interview $record): string => 'Interview ratings: '.(self::applicationOf($record)->candidate?->full_name ?? 'candidate'))
            ->modalContent(fn (CandidateApplication|Interview $record) => view('filament.components.interview-ratings', ['summary' => self::summary(self::applicationOf($record))]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /**
     * An authorised person lets a low-rated candidate go ahead, with a written reason; offered only while a rating holds
     * the candidate back.
     */
    public static function allowAction(): Action
    {
        return Action::make('allowLowRating')
            ->label('Allow to go ahead')
            ->icon('heroicon-o-shield-check')
            ->color('warning')
            ->visible(fn (CandidateApplication $record): bool => self::canAllow($record))
            ->modalHeading(fn (CandidateApplication $record): string => 'Let '.($record->candidate?->full_name ?? 'this candidate').' go ahead?')
            ->modalDescription(fn (CandidateApplication $record): string => app(InterviewRatingService::class)->awaitingPermission($record).' Your permission covers the ratings given so far; a later low rating needs it again.')
            ->modalSubmitActionLabel('Allow to go ahead')
            ->schema([
                Textarea::make('reason')
                    ->label('Why should this candidate go ahead?')
                    ->helperText('Kept in the candidate\'s history with your name.')
                    ->required()
                    ->maxLength(500)
                    ->rows(3),
            ])
            ->action(function (CandidateApplication $record, array $data): void {
                self::guarded('Permission not given', fn () => app(StageTransitionService::class)->allowLowRating($record, auth()->user()?->employee, $data['reason']));

                Notification::make()->title(($record->candidate?->full_name ?? 'The candidate').' can go ahead')->success()->send();
            });
    }

    /**
     * Whether the signed-in person is the one who can let this candidate go ahead on a rating that holds them back.
     */
    public static function canAllow(CandidateApplication $application): bool
    {
        $user = auth()->user();

        return $user?->employee !== null
            && $user->can('pipeline.override')
            && $user->can('transitionStage', $application)
            && self::canView($application)
            && app(InterviewRatingService::class)->awaitingPermission($application) !== null;
    }

    /**
     * Whether the signed-in person may read this application's ratings, and there are any.
     */
    public static function canView(CandidateApplication $application): bool
    {
        $user = auth()->user();

        return $user !== null
            && $user->can('viewAny', InterviewFeedback::class)
            && $user->can('view', $application)
            && $application->loadMissing('interviews.feedback')->interviews->contains(fn (Interview $interview): bool => $interview->feedback->isNotEmpty());
    }

    public static function summary(CandidateApplication $application): InterviewRatingSummary
    {
        return app(InterviewRatingService::class)->summary($application);
    }

    /**
     * Shown above a form whose result would be refused, with the button that lets the candidate go ahead for those who
     * are authorised; hidden while nothing stands in the way.
     */
    public static function notice(CandidateApplication $application, ?string $blocker): Callout
    {
        $canAllow = $blocker !== null && self::canAllow($application);
        $needsSomeoneElse = $blocker !== null && ! $canAllow && app(InterviewRatingService::class)->awaitingPermission($application) !== null;

        return Callout::make('The interview rating is too low to go ahead')
            ->description($blocker.($needsSomeoneElse ? ' An authorised person (override permission) can let the candidate go ahead, with a written reason.' : ''))
            ->danger()
            ->visible($blocker !== null)
            ->columnSpanFull()
            ->actions([
                Action::make('letGoAhead')
                    ->label('Allow to go ahead')
                    ->button()
                    ->size('sm')
                    ->url(fn (): string => CandidateActions::url('allowLowRating', self::allowAction(), $application))
                    ->visible($canAllow),
            ]);
    }

    /**
     * The notice above a form that schedules this round.
     */
    public static function nextRoundNotice(CandidateApplication $application, int $roundNumber): Callout
    {
        $blocker = app(InterviewRatingService::class)->nextRoundBlocker($application, $roundNumber);

        return self::notice($application, $blocker !== null ? "{$blocker} An earlier round can be held again: choose its round number." : null);
    }

    /**
     * @return array{label: string, color: 'success'|'warning'|'danger'|'gray'}
     */
    public static function verdict(InterviewRatingSummary $summary): array
    {
        return match (true) {
            $summary->permission !== null => ['label' => 'Allowed to go ahead', 'color' => 'warning'],
            $summary->passes() === true => ['label' => 'Can go ahead', 'color' => 'success'],
            $summary->passes() === false => ['label' => 'Cannot go ahead', 'color' => 'danger'],
            default => ['label' => 'No minimum to reach', 'color' => 'gray'],
        };
    }

    private static function applicationOf(CandidateApplication|Interview $record): CandidateApplication
    {
        return $record instanceof Interview ? $record->candidateApplication : $record;
    }
}
