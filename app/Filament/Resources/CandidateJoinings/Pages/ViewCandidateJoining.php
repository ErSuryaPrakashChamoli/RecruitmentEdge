<?php

namespace App\Filament\Resources\CandidateJoinings\Pages;

use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Models\CandidateJoining;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqHandovers;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\HtmlString;

/**
 * The joining record, with RMS's formal hand-over to HumIQ (contract 1.1): "Hand over to HumIQ"
 * (approved by a member holding joining.confirm and offers.release, the candidate in their team)
 * once RMS's checks pass, and where the hand-over stands in HumIQ — who must act, and why.
 */
class ViewCandidateJoining extends ViewRecord
{
    protected static string $resource = CandidateJoiningResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('handOverToHumiq')
                ->label(fn (): string => HumiqHandovers::forJoining($this->joining()) !== null ? 'Send hand-over to HumIQ again' : 'Hand over to HumIQ')
                ->icon('heroicon-o-arrow-up-right')
                ->color('primary')
                ->visible(fn (): bool => HumiqConnectionService::current() !== null && $this->mayApprove())
                ->requiresConfirmation()
                ->modalHeading('Hand over to HumIQ')
                ->modalDescription(fn (): HtmlString => $this->handoverDescription())
                ->modalSubmitActionLabel('Approve and send')
                ->action(function (): void {
                    $actor = Filament::auth()->user();
                    abort_unless($actor instanceof User, 403);

                    try {
                        $handover = app(HumiqHandovers::class)->handOver($this->joining(), $actor);
                    } catch (DomainException $e) {
                        Notification::make()->title('Not handed over')->body($e->getMessage())->danger()->persistent()->send();

                        throw new Halt;
                    }

                    Notification::make()->title("Hand-over {$handover->reference} sent to HumIQ")->success()->send();
                }),
            EditAction::make(),
        ];
    }

    public function getSubheading(): ?string
    {
        if (HumiqConnectionService::current() === null || ($handover = HumiqHandovers::forJoining($this->joining())) === null) {
            return null;
        }

        $line = "HumIQ hand-over {$handover->reference}: {$handover->status->label()}";

        if ($handover->action_by !== null && $handover->status->isOpen()) {
            $line .= $handover->action_by === 'sender' ? ' — RMS must act' : ' — waiting on HumIQ HR';
        }

        return $line.($handover->reasons !== null ? ' ('.implode('; ', $handover->reasonLines()).')' : '');
    }

    private function joining(): CandidateJoining
    {
        /** @var CandidateJoining $joining */
        $joining = $this->getRecord();

        return $joining;
    }

    private function mayApprove(): bool
    {
        $actor = Filament::auth()->user();

        return $actor instanceof User && app(HumiqHandovers::class)->mayApprove($actor, $this->joining());
    }

    private function handoverDescription(): HtmlString
    {
        $problems = app(HumiqHandovers::class)->problems($this->joining()->fresh() ?? $this->joining());

        if ($problems === []) {
            return new HtmlString(e('RMS\'s steps are complete. HumIQ receives the candidate, the accepted offer, the joining date and the documents, and creates an upcoming joiner for HR. Your approval is recorded in RMS.'));
        }

        return new HtmlString(e('Not ready yet:').'<ul class="mt-2 list-disc ps-5 text-start">'.collect($problems)->map(fn (string $problem): string => '<li>'.e($problem).'</li>')->implode('').'</ul>');
    }
}
