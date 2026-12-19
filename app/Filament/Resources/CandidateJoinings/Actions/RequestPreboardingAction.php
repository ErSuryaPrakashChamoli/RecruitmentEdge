<?php

namespace App\Filament\Resources\CandidateJoinings\Actions;

use App\Enums\JoiningStatus;
use App\Models\CandidateJoining;
use App\Models\CandidateOnboardingDetail;
use App\Services\CandidateOnboardingService;
use DomainException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;

/**
 * "Send preboarding link": asks the candidate by email for the details HR needs before they join.
 */
class RequestPreboardingAction
{
    public static function make(): Action
    {
        return Action::make('requestPreboarding')
            ->label(fn (CandidateJoining $record): string => self::detail($record)?->requested_at !== null ? 'Send preboarding link again' : 'Send preboarding link')
            ->icon('heroicon-o-envelope')
            ->color('gray')
            ->visible(fn (CandidateJoining $record): bool => in_array($record->status, [JoiningStatus::Expected, JoiningStatus::Confirmed], true) && (bool) auth()->user()?->can('update', $record))
            ->requiresConfirmation()
            ->modalHeading('Send the preboarding link')
            ->modalDescription(fn (CandidateJoining $record): string => 'We email '.($record->candidateApplication?->candidate?->email ?: 'the candidate (no email address yet)')
                .' a link to fill in their personal, address, family, education, experience and KYC details and upload their documents.'
                .(self::detail($record)?->submitted_at !== null ? ' They already submitted: sending it again lets them change what they wrote.' : ''))
            ->modalSubmitActionLabel('Send')
            ->action(function (CandidateJoining $record): void {
                try {
                    app(CandidateOnboardingService::class)->request($record, auth()->user()?->employee);
                } catch (DomainException $e) {
                    Notification::make()->title('Link not sent')->body($e->getMessage())->danger()->persistent()->send();

                    throw new Halt;
                }

                Notification::make()->title('Preboarding link sent')->success()->send();
            });
    }

    private static function detail(CandidateJoining $joining): ?CandidateOnboardingDetail
    {
        return $joining->candidateApplication?->candidate?->onboardingDetail;
    }
}
