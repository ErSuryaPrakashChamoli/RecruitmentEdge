<?php

namespace App\Filament\Resources\CandidateJoinings\Actions;

use App\Models\CandidateJoining;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqCorrections;
use App\Services\Integrations\Humiq\HumiqHandovers;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;

/**
 * For a recruiter, who prepares a hand-over to HumIQ and corrects what comes back, but may not send it: asks the person
 * who may. Shown where they would look for HandOverToHumiqAction.
 */
class AskForHandOverAction
{
    public static function make(): Action
    {
        return Action::make('askForHandOver')
            ->label(fn (CandidateJoining $record): string => HumiqHandovers::forJoining($record) !== null ? 'Ask to send to HumIQ again' : 'Ask to hand over to HumIQ')
            ->icon('heroicon-o-hand-raised')
            ->color('primary')
            ->visible(function (CandidateJoining $record): bool {
                $actor = Filament::auth()->user();

                return $actor instanceof User && HumiqConnectionService::current() !== null && app(HumiqCorrections::class)->mayAsk($actor, $record);
            })
            ->requiresConfirmation()
            ->modalDescription('RMS checks that nothing is missing, then tells the person who may hand candidates over to HumIQ.')
            ->modalSubmitActionLabel('Ask')
            ->action(function (CandidateJoining $record): void {
                $actor = Filament::auth()->user();
                abort_unless($actor instanceof User, 403);

                try {
                    $asked = app(HumiqCorrections::class)->askToHandOver($record, $actor);
                } catch (DomainException $e) {
                    Notification::make()->title('Not asked yet')->body($e->getMessage())->danger()->persistent()->send();

                    throw new Halt;
                }

                Notification::make()->title('Asked '.$asked->pluck('name')->join(', ', ' and '))->success()->send();
            });
    }
}
