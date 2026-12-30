<?php

namespace App\Filament\Resources\CandidateJoinings\Actions;

use App\Models\CandidateJoining;
use App\Models\HumiqHandover;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\Integrations\Humiq\HumiqLateDocuments;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;

/**
 * "Send missing documents to HumIQ": verified documents HumIQ has not got of somebody it already marked as joined (owner,
 * 2026-12-30). Before that they go with "Send hand-over to HumIQ again". For whoever may hand over.
 */
class SendLateDocumentsAction
{
    public static function make(): Action
    {
        return Action::make('sendLateDocumentsToHumiq')
            ->label('Send missing documents to HumIQ')
            ->icon('heroicon-o-paper-clip')
            ->color('primary')
            ->visible(self::maySend(...))
            ->requiresConfirmation()
            ->modalHeading('Send missing documents to HumIQ')
            ->modalDescription(function (CandidateJoining $record): string {
                $handover = HumiqHandovers::forJoining($record);
                $names = $handover instanceof HumiqHandover ? HumiqLateDocuments::names(app(HumiqLateDocuments::class)->owed($handover))->join(', ', ' and ') : '';

                return "HumIQ has not received: {$names}. Only these are added to the person's documents in HumIQ, where HR verifies them. Nothing else changes there.";
            })
            ->modalSubmitActionLabel('Send')
            ->action(function (CandidateJoining $record): void {
                abort_unless(self::maySend($record), 403);

                try {
                    $names = app(HumiqLateDocuments::class)->send(HumiqHandovers::forJoining($record));
                } catch (DomainException $e) {
                    Notification::make()->title('Not sent')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }

                Notification::make()->title('Sent to HumIQ')->body($names->join(', ', ' and '))->success()->send();
            });
    }

    private static function maySend(CandidateJoining $record): bool
    {
        $actor = Filament::auth()->user();

        return $actor instanceof User && app(HumiqLateDocuments::class)->maySend($actor, $record);
    }
}
