<?php

namespace App\Filament\Resources\CandidateJoinings\Pages;

use App\Filament\Resources\CandidateJoinings\Actions\AskForHandOverAction;
use App\Filament\Resources\CandidateJoinings\Actions\HandOverToHumiqAction;
use App\Filament\Resources\CandidateJoinings\Actions\RequestPreboardingAction;
use App\Filament\Resources\CandidateJoinings\Actions\SendLateDocumentsAction;
use App\Filament\Resources\CandidateJoinings\Actions\SendSignedLetterAction;
use App\Filament\Resources\CandidateJoinings\Actions\VerifyJoiningDetailsAction;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\CandidateJoinings\Tables\CandidateJoiningsTable;
use App\Filament\Resources\JoiningAssetRequests\Actions\JoinerAssetActions;
use App\Filament\Resources\JoiningAssetRequests\Tables\JoiningAssetRequestsTable;
use App\Models\CandidateJoining;
use App\Models\HireSeparation;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqCorrection;
use App\Services\Integrations\Humiq\HumiqCorrections;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\Integrations\Humiq\HumiqLateDocuments;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * The joining record, with RMS's formal hand-over to HumIQ (contract 1.1): "Hand over to HumIQ"
 * (approved by a member holding joining.confirm and offers.release, the candidate in their team)
 * once RMS's checks pass, and where the hand-over stands in HumIQ — who must act, and why, and which
 * documents HumIQ still waits for.
 */
class ViewCandidateJoining extends ViewRecord
{
    protected static string $resource = CandidateJoiningResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CandidateJoiningsTable::onboardingDetailsAction(),
            RequestPreboardingAction::make(),
            CandidateJoiningsTable::confirmAction(),
            JoinerAssetActions::askAction(),
            VerifyJoiningDetailsAction::make(),
            CandidateJoiningsTable::markJoinedAction(),
            HandOverToHumiqAction::make(),
            AskForHandOverAction::make(),
            SendSignedLetterAction::make(),
            SendLateDocumentsAction::make(),
            CandidateJoiningsTable::markDocumentsCompletedAction(),
            CandidateJoiningsTable::markOnboardingCompletedAction(),
            CandidateJoiningsTable::otherActions()->button()->color('gray'),
        ];
    }

    public function getSubheading(): ?Htmlable
    {
        $lines = [$this->assetLine(), $this->separationLine()];

        if (HumiqConnectionService::current() !== null) {
            $corrections = app(HumiqCorrections::class)->open((int) $this->joining()->candidate_application_id);
            $handover = HumiqHandovers::forJoining($this->joining());
            $owed = $handover !== null ? HumiqLateDocuments::names(app(HumiqLateDocuments::class)->owed($handover)) : collect();
            array_push($lines, $this->handoverLine(), $owed->isNotEmpty() ? "HumIQ has not received: {$owed->join(', ', ' and ')}." : null, ...$corrections->map(fn (HumiqCorrection $correction): string => "HumIQ asks for a new copy. {$correction->line()}"));
        }

        $lines = array_filter($lines);

        return $lines !== [] ? new HtmlString(implode('<br>', array_map(e(...), $lines))) : null;
    }

    private function assetLine(): ?string
    {
        $request = $this->joining()->assetRequest;

        if ($request === null) {
            return null;
        }

        $note = JoiningAssetRequestsTable::statusNote($request);

        return "Assets ({$request->itemSummary()}): {$request->status->label()}".($note !== null ? " — {$note}" : '');
    }

    /**
     * The person has left: since when, how early, and where the separation stands.
     */
    private function separationLine(): ?string
    {
        $separation = HireSeparation::query()->live()->where('candidate_joining_id', $this->joining()->id)->latest('id')->first();

        return $separation !== null
            ? "Separation {$separation->reference}: left on {$separation->last_working_day->format('d M Y')}, {$separation->days_served} days after joining ({$separation->alert->label()}) — {$separation->status->label()}"
            : null;
    }

    private function handoverLine(): ?string
    {
        $handover = HumiqHandovers::forJoining($this->joining());

        if ($handover === null) {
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
