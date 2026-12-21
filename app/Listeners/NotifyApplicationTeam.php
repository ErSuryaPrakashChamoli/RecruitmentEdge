<?php

namespace App\Listeners;

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\JoiningStatus;
use App\Events\ApplicationAssigned;
use App\Events\ApplicationMovedToRequisition;
use App\Events\CandidateStageChanged;
use App\Listeners\Concerns\TellsStaff;
use App\Models\CandidateApplication;
use App\Models\RecruitmentRequisition;
use App\Services\Notices\StaffAudience;
use App\Services\Notices\StaffNotices;
use App\Services\OfferService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Tells a recruiter what somebody else did with their candidate, and the manager when a candidate who was already
 * selected is lost. An ordinary move from stage to stage is on the candidate's page and tells nobody. Discovered
 * automatically.
 */
class NotifyApplicationTeam implements ShouldBeEncrypted, ShouldQueue
{
    use TellsStaff;

    private const string CATEGORY = 'Candidates';

    public function __construct(
        private readonly StaffNotices $notices,
        private readonly StaffAudience $audience,
    ) {}

    public function shouldQueue(object $event): bool
    {
        return ! $event instanceof CandidateStageChanged
            || $event->statusChanged()
            || ($event->previousStage !== $event->newStage && in_array($event->newStage, [CandidateStage::Selected, CandidateStage::Joined], true));
    }

    public function handleAssigned(ApplicationAssigned $event): void
    {
        $application = $this->application($event->applicationId);

        if ($application?->status !== ApplicationStatus::Active || $application->recruiter === null) {
            return;
        }

        $name = $application->candidate->full_name;
        $position = StaffNotices::position($application->requisition);
        $key = "application-assigned-{$application->id}-{$application->recruiter_id}-{$event->assignedAt}";

        $this->notices->tell(
            [$application->recruiter->user],
            self::CATEGORY,
            $event->previousRecruiterId === null ? 'New candidate for you' : 'Candidate given to you',
            "{$name}, for {$position}, is now yours. Stage: {$application->current_stage->label()}.",
            'info',
            $application,
            $key,
            $event->actorUserId,
        );

        if ($event->previousRecruiterId !== null && $event->previousRecruiterId !== $application->recruiter_id) {
            $this->notices->tell(
                $this->audience->employees([$event->previousRecruiterId]),
                self::CATEGORY,
                'Candidate given to another recruiter',
                "{$name}, for {$position}, is now with {$application->recruiter->fullName()}.",
                'info',
                $application,
                $key,
                $event->actorUserId,
            );
        }
    }

    public function handleMoved(ApplicationMovedToRequisition $event): void
    {
        $application = $this->application($event->applicationId);

        if ($application === null) {
            return;
        }

        $from = RecruitmentRequisition::query()->withTrashed()->find($event->fromRequisitionId);
        $to = RecruitmentRequisition::query()->withTrashed()->find($event->toRequisitionId);

        $this->notices->tell(
            [$application->recruiter?->user],
            self::CATEGORY,
            'Candidate moved to another requisition',
            "{$application->candidate->full_name} was moved from ".StaffNotices::position($from).' to '.StaffNotices::position($to).'.',
            'info',
            $application,
            "application-moved-{$application->id}-{$event->fromRequisitionId}-{$event->toRequisitionId}",
            $event->actorUserId,
        );
    }

    public function handleStageChanged(CandidateStageChanged $event): void
    {
        $application = $event->application;
        $event->statusChanged() ? $this->statusChanged($event, $application) : $this->stageReached($event, $application);
    }

    private function statusChanged(CandidateStageChanged $event, CandidateApplication $application): void
    {
        // A declined offer closes the application too, and has its own notice (NotifyOfferTeam).
        if ($application->status !== $event->newStatus || $event->remarks === OfferService::DECLINED_REMARK) {
            return;
        }

        $person = $application->candidate->full_name.', for '.StaffNotices::position($application->requisition);
        $by = $event->actor !== null ? " by {$event->actor->fullName()}" : '';
        $why = StaffNotices::reason(match ($event->newStatus) {
            ApplicationStatus::Rejected => $application->rejectionReason?->name,
            ApplicationStatus::Dropout => $application->dropoutReason?->name,
            ApplicationStatus::OnHold => str((string) $event->remarks)->after(ApplicationStatus::OnHold->label().': ')->toString(),
            ApplicationStatus::Active => null,
        });
        $didNotJoin = $application->joining?->status === JoiningStatus::NoShow;

        [$title, $body, $color] = match ($event->newStatus) {
            ApplicationStatus::Rejected => ['Candidate rejected', "{$person}, was rejected{$by}.{$why}", 'warning'],
            ApplicationStatus::Dropout => [$didNotJoin ? 'Candidate did not join' : 'Candidate dropped out', $person.($didNotJoin ? ', did not join.' : ', dropped out.').$why, 'danger'],
            ApplicationStatus::OnHold => ['Candidate put on hold', "{$person}, was put on hold{$by}.{$why}", 'warning'],
            ApplicationStatus::Active => ['Candidate is active again', "{$person}, is active again. Stage: {$application->current_stage->label()}.", 'info'],
        };

        $isLostAfterSelection = in_array($event->newStatus, [ApplicationStatus::Rejected, ApplicationStatus::Dropout], true)
            && $application->current_stage->order() >= CandidateStage::Selected->order();

        $this->notices->tell(
            [$application->recruiter?->user, $isLostAfterSelection ? $this->audience->managerOf($application) : null],
            self::CATEGORY,
            $title,
            $body,
            $color,
            $application,
            "application-status-{$application->id}-".$this->latestChange($application),
            $event->actor?->user?->id,
        );
    }

    private function stageReached(CandidateStageChanged $event, CandidateApplication $application): void
    {
        if ($application->status !== ApplicationStatus::Active) {
            return;
        }

        if ($event->newStage === CandidateStage::Selected && $application->current_stage === CandidateStage::Selected) {
            $this->notices->tell(
                [$application->recruiter?->user],
                self::CATEGORY,
                'Candidate selected',
                "{$application->candidate->full_name} was selected for ".StaffNotices::position($application->requisition).'. The next step is the offer.',
                'success',
                $application,
                "application-selected-{$application->id}-".$this->latestChange($application),
                $event->actor?->user?->id,
            );
        }

        if ($event->newStage === CandidateStage::Joined && $application->joining?->status === JoiningStatus::Joined) {
            $this->joined($event, $application);
        }
    }

    private function joined(CandidateStageChanged $event, CandidateApplication $application): void
    {
        $requisition = $application->requisition;

        $this->notices->tell(
            [
                $application->recruiter?->user,
                $this->audience->managerOf($application),
                ...$this->audience->employees([$requisition?->hiring_manager_id, $requisition?->created_by]),
            ],
            'Joining',
            'Candidate joined',
            "{$application->candidate->full_name} joined for ".StaffNotices::position($requisition)." on {$application->joining->actual_doj->format('d M Y')}.",
            'success',
            $application,
            "candidate-joined-{$application->id}",
            $event->actor?->user?->id,
        );
    }

    private function latestChange(CandidateApplication $application): int
    {
        return (int) $application->stageHistory()->reorder()->max('id');
    }

    private function application(int $id): ?CandidateApplication
    {
        return CandidateApplication::query()->with('candidate', 'requisition.designation', 'recruiter.user')->find($id);
    }
}
