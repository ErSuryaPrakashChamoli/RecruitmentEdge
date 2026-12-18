<?php

namespace App\Filament\Resources\CandidateJoinings\Actions;

use App\Models\CandidateJoining;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\OfferCompensation;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\HtmlString;

/**
 * "Hand over to HumIQ" (contract 1.1): approved by a member holding joining.confirm and offers.release, the candidate
 * in their team. On the joining page and on the candidate page.
 */
class HandOverToHumiqAction
{
    public static function make(): Action
    {
        return Action::make('handOverToHumiq')
            ->label(fn (CandidateJoining $record): string => HumiqHandovers::forJoining($record) !== null ? 'Send hand-over to HumIQ again' : 'Hand over to HumIQ')
            ->icon('heroicon-o-arrow-up-right')
            ->color('primary')
            ->visible(fn (CandidateJoining $record): bool => HumiqConnectionService::current() !== null && self::mayApprove($record))
            ->requiresConfirmation()
            ->modalHeading('Hand over to HumIQ')
            ->modalDescription(fn (CandidateJoining $record): HtmlString => self::description($record))
            ->modalSubmitActionLabel('Approve and send')
            ->action(function (CandidateJoining $record): void {
                $actor = Filament::auth()->user();
                abort_unless($actor instanceof User, 403);

                try {
                    $handover = app(HumiqHandovers::class)->handOver($record, $actor);
                } catch (DomainException $e) {
                    Notification::make()->title('Not handed over')->body($e->getMessage())->danger()->persistent()->send();

                    throw new Halt;
                }

                Notification::make()->title("Hand-over {$handover->reference} sent to HumIQ")->success()->send();
            });
    }

    /**
     * The CTC HumIQ will receive, for the approver to check before it becomes a salary there.
     */
    private static function pay(CandidateJoining $joining): string
    {
        if (! Filament::auth()->user()?->can('compensation.view')) {
            return '';
        }

        return '<br><br>'.e('CTC sent: '.OfferCompensation::describe((float) $joining->offer?->offered_ctc).'. HumIQ works out the salary breakup from it with its own salary structure.');
    }

    private static function mayApprove(CandidateJoining $joining): bool
    {
        $actor = Filament::auth()->user();

        return $actor instanceof User && app(HumiqHandovers::class)->mayApprove($actor, $joining);
    }

    private static function description(CandidateJoining $joining): HtmlString
    {
        $problems = app(HumiqHandovers::class)->problems($joining->fresh() ?? $joining);

        if ($problems === []) {
            return new HtmlString(e('RMS\'s steps are complete. HumIQ receives the candidate, the accepted offer, the joining date and the documents, and creates an upcoming joiner for HR. Your approval is recorded in RMS.').self::pay($joining));
        }

        return new HtmlString(e('Not ready yet:').'<ul class="mt-2 list-disc ps-5 text-start">'.collect($problems)->map(fn (string $problem): string => '<li>'.e($problem).'</li>')->implode('').'</ul>');
    }
}
