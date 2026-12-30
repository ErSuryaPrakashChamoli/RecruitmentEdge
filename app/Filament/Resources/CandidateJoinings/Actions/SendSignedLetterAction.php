<?php

namespace App\Filament\Resources\CandidateJoinings\Actions;

use App\Models\CandidateJoining;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqSignedLetters;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;

/**
 * "Send signed letter to HumIQ": for somebody handed over without the copy of the offer letter they signed (owner,
 * 2026-12-30), also when HumIQ marked them as joined. For whoever may hand over.
 */
class SendSignedLetterAction
{
    public static function make(): Action
    {
        return Action::make('sendSignedLetterToHumiq')
            ->label('Send signed letter to HumIQ')
            ->icon('heroicon-o-pencil-square')
            ->color('primary')
            ->visible(fn (CandidateJoining $record): bool => ($actor = Filament::auth()->user()) instanceof User && app(HumiqSignedLetters::class)->maySend($actor, $record))
            ->requiresConfirmation()
            ->modalHeading('Send the signed offer letter to HumIQ')
            ->modalDescription('This person was handed over without the copy of the offer letter they signed. Only that letter is added to their documents in HumIQ, where HR verifies it.')
            ->modalSubmitActionLabel('Send')
            ->action(function (CandidateJoining $record): void {
                $actor = Filament::auth()->user();
                abort_unless($actor instanceof User && app(HumiqSignedLetters::class)->maySend($actor, $record), 403);

                try {
                    app(HumiqSignedLetters::class)->send($record);
                } catch (DomainException $e) {
                    Notification::make()->title('Not sent')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }

                Notification::make()->title('Signed letter sent to HumIQ')->success()->send();
            });
    }
}
