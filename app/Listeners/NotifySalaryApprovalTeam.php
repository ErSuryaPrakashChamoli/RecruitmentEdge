<?php

namespace App\Listeners;

use App\Enums\SalaryApprovalMove;
use App\Enums\SalaryApprovalStatus;
use App\Events\SalaryApprovalMoved;
use App\Listeners\Concerns\TellsStaff;
use App\Models\SalaryApproval;
use App\Services\Notices\StaffNotices;
use App\Services\SalaryApprovals\SalaryApprovals;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Tells the approvers of a level that a salary waits for them, and whoever sent it what they decided. Never an amount,
 * nor what was written about one: a notice is read over someone's shoulder. Discovered automatically.
 */
class NotifySalaryApprovalTeam implements ShouldBeEncrypted, ShouldQueue
{
    use TellsStaff;

    private const string CATEGORY = 'Offers';

    public function __construct(
        private readonly StaffNotices $notices,
        private readonly SalaryApprovals $approvals,
    ) {}

    public function handle(SalaryApprovalMoved $event): void
    {
        $approval = SalaryApproval::query()->with(['steps.level', 'offer.candidateApplication'])->find($event->approvalId);

        if ($approval === null) {
            return;
        }

        match ($event->move) {
            SalaryApprovalMove::WaitsAtLevel => $this->askTheLevel($approval),
            SalaryApprovalMove::Approved => $this->tellTheRecruiter($approval, $event, SalaryApprovalStatus::Approved),
            SalaryApprovalMove::SentBack => $this->tellTheRecruiter($approval, $event, SalaryApprovalStatus::SentBack),
        };
    }

    private function askTheLevel(SalaryApproval $approval): void
    {
        $step = $approval->currentStep();

        // Decided or taken back before this ran.
        if ($step === null) {
            return;
        }

        // No actor to leave out: whoever sent it is no approver of it, and somebody at two levels is asked at each.
        $this->notices->tell(
            $this->approvals->approversNow($approval),
            self::CATEGORY,
            'Salary waiting for your approval',
            "The salary for {$this->about($approval)} is waiting for your approval (level {$step->position} of {$approval->steps->count()}, {$step->name}). You can change it before you approve it.",
            'warning',
            $approval,
            "salary-approval-{$approval->id}-level-{$step->position}",
            alsoByEmail: true,
        );
    }

    private function tellTheRecruiter(SalaryApproval $approval, SalaryApprovalMoved $event, SalaryApprovalStatus $as): void
    {
        if ($approval->status !== $as) {
            return;
        }

        $isRevision = $approval->offer_revision_id !== null;

        [$title, $body, $color] = $as === SalaryApprovalStatus::Approved
            ? ['Salary approved', "The salary for {$this->about($approval)} is approved".($approval->isRevised() ? ', with changes by the approvers' : '').'. You can '.($isRevision ? 'release the revision' : 'send the offer to the candidate').' now.', 'success']
            : ['Salary sent back', "The salary for {$this->about($approval)} was sent back to you. Open it to read why, change the salary, then send it for approval again.", 'danger'];

        $this->notices->tell(
            [$approval->requester, $approval->offer->candidateApplication->recruiter?->user],
            self::CATEGORY,
            $title,
            $body,
            $color,
            $as === SalaryApprovalStatus::Approved ? $approval->offer : $approval,
            "salary-approval-{$approval->id}-{$as->value}",
            $event->actorUserId,
            alsoByEmail: true,
        );
    }

    /**
     * "Asha Rao, for REQ-1 (Sales Executive)".
     */
    private function about(SalaryApproval $approval): string
    {
        $application = $approval->offer->candidateApplication;

        return $application->candidate->full_name.', for '.StaffNotices::position($application->requisition);
    }
}
