<?php

namespace App\Filament\Resources\CandidateJoinings\Pages;

use App\Filament\Resources\CandidateJoinings\Actions\HandOverToHumiqAction;
use App\Filament\Resources\CandidateJoinings\Actions\RequestPreboardingAction;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\CandidateJoinings\Tables\CandidateJoiningsTable;
use App\Models\CandidateJoining;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqHandovers;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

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
            CandidateJoiningsTable::onboardingDetailsAction(),
            RequestPreboardingAction::make(),
            HandOverToHumiqAction::make(),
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
}
