<?php

namespace App\Filament\Resources\CandidateJoinings\Actions;

use App\Filament\Concerns\GuardsDomainExceptions;
use App\Models\CandidateJoining;
use App\Models\User;
use App\Services\JoiningVerificationService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;

/**
 * "Verify details": the recruiter confirms that what the candidate filled in is right. The documents are verified one by
 * one in their table; Mark Joined and the hand-over to HumIQ wait for both.
 */
class VerifyJoiningDetailsAction
{
    use GuardsDomainExceptions;

    public static function make(): Action
    {
        return Action::make('verifyJoiningDetails')
            ->label('Verify details')
            ->icon('heroicon-o-check-badge')
            ->color('success')
            ->visible(function (CandidateJoining $record): bool {
                $detail = $record->candidateApplication?->candidate?->onboardingDetail;

                return $detail !== null && $detail->details_verified_at === null && ($record->isToCome() || $record->awaitsHumiq()) && (bool) auth()->user()?->can('update', $record);
            })
            ->requiresConfirmation()
            ->modalHeading('Verify the joining details')
            ->modalDescription('Confirm that you compared the saved details with the documents and that they are right. Something is wrong? Send the preboarding link again and say what to correct. Details that change later have to be verified again.')
            ->modalSubmitActionLabel('They are right')
            ->action(function (CandidateJoining $record): void {
                $actor = Filament::auth()->user();
                abort_unless($actor instanceof User, 403);

                self::guarded('Not verified', fn () => app(JoiningVerificationService::class)->verifyDetails($record, $actor));
                $record->unsetRelation('candidateApplication');

                Notification::make()->title('Joining details verified')->success()->send();
            });
    }
}
