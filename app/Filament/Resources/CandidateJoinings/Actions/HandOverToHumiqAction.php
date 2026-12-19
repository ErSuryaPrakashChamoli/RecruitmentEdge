<?php

namespace App\Filament\Resources\CandidateJoinings\Actions;

use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\Offers\Schemas\HumiqPlacementFields;
use App\Models\CandidateJoining;
use App\Models\Offer;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\OfferCompensation;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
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
            ->requiresConfirmation(fn (): bool => ! HumiqPlacementFields::available())
            ->modalHeading('Hand over to HumIQ')
            ->modalDescription(fn (CandidateJoining $record): HtmlString => self::description($record))
            ->modalSubmitActionLabel('Approve and send')
            ->fillForm(function (CandidateJoining $record): array {
                // The approver chooses from what HumIQ has now.
                app(HumiqCatalogues::class)->refreshIfOld();

                return [...($record->offer?->only(array_keys(Offer::HUMIQ)) ?? []), 'humiq_position' => (array) $record->humiq_position];
            })
            ->schema([
                Section::make('Employment and salary in HumIQ')
                    ->columns(['default' => 1, 'md' => 2])
                    ->visible(fn (CandidateJoining $record): bool => $record->offer_id !== null && HumiqPlacementFields::available())
                    ->description('Chosen from HumIQ\'s own lists, so HumIQ works out the salary from exactly what you approve here.')
                    ->schema(HumiqPlacementFields::make(matching: true)),
            ])
            ->action(function (CandidateJoining $record, array $data): void {
                $actor = Filament::auth()->user();
                abort_unless($actor instanceof User, 403);

                try {
                    $handover = app(HumiqHandovers::class)->handOver($record, $actor, $data);
                } catch (DomainException $e) {
                    Notification::make()->title('Not handed over')->body($e->getMessage())->danger()->persistent()->send();

                    throw new Halt;
                }

                Notification::make()->title("Hand-over {$handover->reference} sent to HumIQ")->success()->send();
            });
    }

    /**
     * The pay HumIQ will receive, for the approver to check before it becomes a salary there.
     */
    private static function pay(CandidateJoining $joining): string
    {
        if (! Filament::auth()->user()?->can('compensation.view')) {
            return '';
        }

        $offer = $joining->offer;
        $variable = (float) $offer?->variable_salary;
        $bonus = (float) $offer?->joining_bonus;

        return '<br><br>'.e('CTC sent: '.OfferCompensation::describe((float) $offer?->offered_ctc)
            .($variable > 0 ? ', of which '.OfferCompensation::money($variable).' is variable pay' : '').'.'
            .($bonus > 0 ? ' Joining bonus '.OfferCompensation::money($bonus).', paid once on top.' : '')
            .' HumIQ works out the salary breakup from it with its own salary structure.');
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
            return new HtmlString(e('RMS\'s steps are complete. HumIQ receives the candidate with all their onboarding details, the employment details, the accepted offer, the joining date and the documents, creates an upcoming joiner and tells HR. Your approval is recorded in RMS.').self::pay($joining));
        }

        return new HtmlString(e('Not ready yet:').'<ul class="mt-2 list-disc ps-5 text-start">'.collect($problems)->map(fn (string $problem): string => '<li>'.e($problem).'</li>')->implode('').'</ul>'
            .'<p class="mt-3"><a class="underline" href="'.e(CandidateJoiningResource::getUrl('onboarding', ['record' => $joining])).'">Open the onboarding details</a></p>');
    }
}
