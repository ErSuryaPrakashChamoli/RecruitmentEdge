<?php

namespace App\Filament\Resources\InformationSheets\Actions;

use App\Filament\Resources\CandidateApplications\Actions\ApplicationActions;
use App\Filament\Resources\InformationSheets\InformationSheetResource;
use App\Filament\Support\CandidateActions;
use App\Filament\Support\OpeningPlaces;
use App\Models\CandidateApplication;
use App\Models\CandidateInformationSheet;
use App\Services\InformationSheets\InformationFormGate;
use App\Services\Openings\RequisitionOpenings;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Livewire\Component as LivewireComponent;

/**
 * Scheduling a candidate's first interview starts with their information form (InformationFormGate). An action built
 * here asks for what it schedules once the form is in; until then the same button sends the form, so nobody has to look
 * for it elsewhere. Where the application is picked inside the form, notice() leads to that button. Once every opening of
 * the requisition is filled there is nothing left to schedule, and the window says so instead (RequisitionOpenings).
 */
class FormBeforeInterview
{
    /**
     * @param  Closure(CandidateApplication): string  $heading
     * @param  Closure(CandidateApplication): array<int, Component>  $fields
     * @param  Closure(CandidateApplication, array<string, mixed>): void  $run
     */
    public static function then(Action $action, Closure $heading, string $submitLabel, Closure $fields, Closure $run): Action
    {
        return $action
            ->modalHeading(fn (CandidateApplication $record): string => match (true) {
                self::filledBlocker($record) !== null => 'This position is filled',
                self::isMissing($record) => 'Information form needed from '.($record->candidate?->full_name ?? 'this candidate'),
                default => $heading($record),
            })
            ->modalSubmitActionLabel(fn (CandidateApplication $record): string => match (true) {
                ! self::isMissing($record) => $submitLabel,
                InformationSheetActions::waitingFor($record) !== null => 'Send form again',
                default => 'Send form',
            })
            ->modalSubmitAction(fn (Action $action, CandidateApplication $record): Action|false => self::filledBlocker($record) !== null || (self::isMissing($record) && ! InformationSheetActions::canSendFor($record)) ? false : $action)
            // Null leaves the fields their own defaults.
            ->fillForm(fn (CandidateApplication $record): ?array => self::isMissing($record) ? ['channels' => InformationSheetActions::defaultChannels($record->candidate)] : null)
            ->schema(fn (CandidateApplication $record): array => match (true) {
                self::filledBlocker($record) !== null => [OpeningPlaces::notice($record, self::filledBlocker($record))],
                self::isMissing($record) => [self::callout($record), ...(InformationSheetActions::canSendFor($record) ? [InformationSheetActions::channels()] : [])],
                default => $fields($record),
            })
            ->action(function (CandidateApplication $record, array $data, LivewireComponent $livewire) use ($run): void {
                if (self::isMissing($record)) {
                    InformationSheetActions::sendFor($record, $data, $livewire);

                    return;
                }

                // The form came back while this window still offered to send it.
                if (array_key_exists('channels', $data)) {
                    Notification::make()->title('The information form is here')->body('You can schedule the interview now.')->success()->send();

                    return;
                }

                $run($record, $data);
            });
    }

    /**
     * The reason an interview cannot be scheduled yet, with the button that settles it.
     */
    public static function notice(CandidateApplication $application): Callout
    {
        return self::callout($application, withSend: true);
    }

    private static function callout(CandidateApplication $application, bool $withSend = false): Callout
    {
        $held = app(InformationFormGate::class)->awaitingCheck($application);
        $waiting = InformationSheetActions::waitingFor($application);

        return Callout::make('The information form is needed first')
            ->description(app(InformationFormGate::class)->blocker($application))
            ->warning()
            ->actions(array_filter([
                $held !== null ? self::openForm($held, 'Check the form') : null,
                $held === null && $waiting?->submitted_at !== null ? self::openForm($waiting, 'Open the form') : null,
                $withSend && $held === null ? self::sendForm($application) : null,
            ]));
    }

    private static function openForm(CandidateInformationSheet $sheet, string $label): Action
    {
        return Action::make('openInformationForm')
            ->label($label)
            ->button()
            ->size('sm')
            ->url(fn (): string => InformationSheetResource::getUrl('view', ['record' => $sheet]))
            ->visible(fn (): bool => InformationSheetResource::getEloquentQuery()->whereKey($sheet->id)->exists());
    }

    private static function sendForm(CandidateApplication $application): Action
    {
        return Action::make('sendInformationForm')
            ->label('Send the form')
            ->button()
            ->size('sm')
            ->url(fn (): string => CandidateActions::url('scheduleInterview', ApplicationActions::scheduleInterview(), $application))
            ->visible(fn (): bool => (bool) auth()->user()?->can('interviews.manage') && InformationSheetActions::canSendFor($application));
    }

    private static function filledBlocker(CandidateApplication $application): ?string
    {
        return app(RequisitionOpenings::class)->filledBlocker($application);
    }

    private static function isMissing(CandidateApplication $application): bool
    {
        return app(InformationFormGate::class)->isMissing($application);
    }
}
