<?php

namespace App\Filament\Resources\CandidateApplications\Pages;

use App\Enums\CandidateStage;
use App\Filament\Resources\CandidateApplications\Actions\ApplicationActions;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\CandidateApplications\Tables\CandidateApplicationsTable;
use App\Filament\Resources\InformationSheets\Concerns\SharesInformationForm;
use App\Filament\Support\InterviewRatings;
use App\Models\CandidateApplication;
use App\Models\RequisitionPipelineStage;
use App\Services\CandidateTimelineService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The Candidate 360 command center (Stage 4, Module 1). A custom $view wraps a new header/journey
 * /timeline above Filament's own {{ $this->content }} — which keeps every existing tab (Overview
 * infolist, Stage History/Interviews/Offers/Activities relation managers) rendering exactly as it
 * already does. Quick stage actions reuse the exact same Action builders as the index table
 * (CandidateApplicationsTable::advanceStageAction() etc.) rather than a second implementation, so
 * there is only ever one place that calls StageTransitionService for these transitions.
 */
class ViewCandidateApplication extends ViewRecord
{
    use SharesInformationForm;

    protected static string $resource = CandidateApplicationResource::class;

    protected string $view = 'filament.resources.candidate-applications.view';

    public function getTitle(): string
    {
        return $this->getRecord()->candidate->full_name;
    }

    protected function getHeaderActions(): array
    {
        return [
            // The step that comes next stands out; everything else stays quiet or in a menu.
            CandidateApplicationsTable::advanceStageAction(),
            ApplicationActions::selectCandidate(),
            CandidateApplicationsTable::raiseOfferAction(),
            EditAction::make()->color('gray'),
            ActionGroup::make([
                InterviewRatings::action(),
                InterviewRatings::allowAction(),
                ApplicationActions::inviteToSelfSchedule(),
                ApplicationActions::talentSignal(),
                // Phase 8.3: moving an application and reassigning its recruiter are explicit operations.
                CandidateApplicationsTable::moveToRequisitionAction(),
                CandidateApplicationsTable::reassignRecruiterAction(),
            ])->label('More')->icon('heroicon-m-ellipsis-horizontal')->button()->color('gray'),
            ActionGroup::make([
                CandidateApplicationsTable::holdAction(),
                CandidateApplicationsTable::reactivateAction(),
                CandidateApplicationsTable::rejectAction(),
                CandidateApplicationsTable::dropoutAction(),
            ])->label('Hold or reject')->icon('heroicon-o-hand-raised')->button()->color('gray'),
        ];
    }

    /**
     * The requisition's configured pipeline when it has one (so custom stages appear in the
     * journey), else the canonical stage list.
     *
     * @return array<int, array{key: string, label: string, state: string}>
     */
    public function getJourneySteps(): array
    {
        /** @var CandidateApplication $record */
        $record = $this->getRecord();
        $isTerminal = in_array($record->status->value, ['rejected', 'dropout'], true);

        $state = fn (int $position, int $current): string => match (true) {
            $position < $current => 'completed',
            $position === $current => $isTerminal ? 'terminal' : 'current',
            default => 'upcoming',
        };

        $pipeline = $record->pipeline_stage_id !== null ? $record->requisition?->pipelineStages()->get() : null;

        if ($pipeline !== null && $pipeline->isNotEmpty()) {
            $currentPosition = (int) $pipeline->search(fn (RequisitionPipelineStage $stage) => $stage->id === $record->pipeline_stage_id);

            return $pipeline->values()
                ->map(fn (RequisitionPipelineStage $stage, int $position) => ['key' => $stage->code, 'label' => $stage->name, 'state' => $state($position, $currentPosition)])
                ->all();
        }

        $currentOrder = $record->current_stage->order();

        return collect(CandidateStage::cases())
            ->map(fn (CandidateStage $stage) => ['key' => $stage->value, 'label' => $stage->label(), 'state' => $state($stage->order(), $currentOrder)])
            ->all();
    }

    /**
     * A single reverse-chronological feed merging every event type touching this application —
     * built by CandidateTimelineService, which reads each existing source table plus the unified
     * timeline's own events (notes, portal, referrals, self-scheduling) and never computes a new
     * fact.
     *
     * @return Collection<int, array{icon: string, color: string, title: string, subtitle: ?string, meta: ?string, at: Carbon}>
     */
    public function getTimeline(): Collection
    {
        /** @var CandidateApplication $record */
        $record = $this->getRecord();

        return app(CandidateTimelineService::class)->forApplication($record);
    }

    /**
     * The two buttons beside the candidate's contact details and the "Update" button of the next
     * follow-up mount these by name (see the page's view).
     */
    public function scheduleInterviewAction(): Action
    {
        return ApplicationActions::scheduleInterview()->record(fn (): CandidateApplication => $this->getRecord());
    }

    public function addFollowupAction(): Action
    {
        return ApplicationActions::addFollowup();
    }

    public function updateNextFollowupAction(): Action
    {
        return ApplicationActions::updateNextFollowup();
    }
}
