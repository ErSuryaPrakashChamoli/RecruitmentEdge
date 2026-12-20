<?php

namespace App\Listeners;

use App\Enums\ApplicationStatus;
use App\Enums\RequisitionStatus;
use App\Events\RequisitionRecruitersChanged;
use App\Events\RequisitionStatusChanged;
use App\Listeners\Concerns\TellsStaff;
use App\Models\Employee;
use App\Models\RecruitmentRequisition;
use App\Services\Notices\StaffAudience;
use App\Services\Notices\StaffNotices;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Collection;

/**
 * Tells whoever has to decide on a requisition, whoever raised it, and whoever works on it. A requisition that was never
 * opened is known to its requester only, so the recruiters hear of it when it opens. Discovered automatically.
 */
class NotifyRequisitionTeam implements ShouldBeEncrypted, ShouldQueue
{
    use TellsStaff;

    private const string CATEGORY = 'Requisitions';

    public function __construct(
        private readonly StaffNotices $notices,
        private readonly StaffAudience $audience,
    ) {}

    public function handleStatusChanged(RequisitionStatusChanged $event): void
    {
        $requisition = $event->requisition;

        if ($requisition->status !== $event->to) {
            return;
        }

        $change = $requisition->statusHistory()->reorder()->where('to_status', $event->to->value)->latest('id')->first();
        $name = StaffNotices::position($requisition);
        $reason = StaffNotices::reason($change?->remarks);
        $wasWorkedOn = in_array($event->from, [RequisitionStatus::Open, RequisitionStatus::OnHold], true);
        $requester = $this->audience->employees([$requisition->created_by]);
        $tell = fn (Collection $people, string $title, string $body, string $color, bool $alsoByEmail = false) => $this->notices->tell(
            $people, self::CATEGORY, $title, $body, $color, $requisition,
            "requisition-{$requisition->id}-{$event->to->value}-".($change->id ?? 0),
            $event->actor?->user?->id,
            alsoByEmail: $alsoByEmail,
        );

        match ($event->to) {
            RequisitionStatus::PendingApproval => $tell(
                $this->audience->approversOf($requisition)->whereNotIn('id', $requester->pluck('id')),
                'Requisition waiting for your approval',
                "{$name}, {$this->openings($requisition)}".($requisition->createdBy !== null ? ", raised by {$requisition->createdBy->fullName()}" : '').'.',
                'warning',
                alsoByEmail: true,
            ),
            RequisitionStatus::Approved => $tell($requester, 'Requisition approved', "{$name} was approved. Open it so that recruiting can start.", 'success'),
            RequisitionStatus::Draft => $tell($requester, 'Requisition sent back to you', "{$name} was not approved. Change it and submit it again.{$reason}", 'warning'),
            RequisitionStatus::Open => $event->from === RequisitionStatus::OnHold
                ? $tell($this->team($requisition), 'Requisition is open again', "{$name} is no longer on hold. Continue with its candidates.", 'info')
                : $this->opened($requisition, $tell),
            RequisitionStatus::OnHold => $tell($this->team($requisition), 'Requisition put on hold', "{$name} is on hold. Nobody new can be added to it for now.{$reason}", 'warning'),
            RequisitionStatus::Closed => $tell($this->team($requisition), 'Requisition closed', "{$name} is closed.{$reason}", 'info'),
            RequisitionStatus::Cancelled => $tell($wasWorkedOn ? $this->team($requisition) : $requester, 'Requisition cancelled', "{$name} was cancelled.{$reason}", 'danger'),
        };
    }

    public function handleRecruitersChanged(RequisitionRecruitersChanged $event): void
    {
        $requisition = RecruitmentRequisition::query()->find($event->requisitionId);

        if ($requisition?->status !== RequisitionStatus::Open) {
            return;
        }

        $name = StaffNotices::position($requisition);
        $assigned = $requisition->recruiters()->pluck('employees.id');

        foreach ($this->audience->employees($assigned->intersect($event->addedIds)) as $recruiter) {
            $this->notices->tell([$recruiter], self::CATEGORY, 'New requisition for you', $this->newWork($requisition), 'info', $requisition, "requisition-recruiter-added-{$requisition->id}-{$event->changedAt}", $event->actorUserId);
        }

        foreach ($this->audience->employees(collect($event->removedIds)->diff($assigned)) as $recruiter) {
            $open = $requisition->applications()->where('recruiter_id', $recruiter->employee_id)->where('status', ApplicationStatus::Active->value)->count();

            $this->notices->tell(
                [$recruiter],
                self::CATEGORY,
                'You were taken off a requisition',
                "{$name} is no longer assigned to you.".($open > 0 ? " {$open} active ".str('candidate')->plural($open).' on it '.($open === 1 ? 'is' : 'are').' still yours.' : ''),
                'warning',
                $requisition,
                "requisition-recruiter-removed-{$requisition->id}-{$event->changedAt}",
                $event->actorUserId,
            );
        }
    }

    /**
     * @param  callable(Collection, string, string, string): void  $tell
     */
    private function opened(RecruitmentRequisition $requisition, callable $tell): void
    {
        $name = StaffNotices::position($requisition);
        $recruiters = $requisition->recruiters()->with('user')->get();

        $tell($this->audience->employees($recruiters->modelKeys()), 'New requisition for you', $this->newWork($requisition), 'info');

        $tell(
            $this->audience->employees([$requisition->manager_id, $requisition->assistant_manager_id, $requisition->hiring_manager_id])
                ->whereNotIn('id', $recruiters->map(fn (Employee $recruiter): ?int => $recruiter->user?->id)->filter()),
            'Requisition opened',
            "{$name}, {$this->openings($requisition)}, is open. ".($recruiters->isEmpty()
                ? 'No recruiter is assigned to it yet.'
                : 'Given to '.$recruiters->map(fn (Employee $recruiter): string => $recruiter->fullName())->join(', ', ' and ').'.'),
            $recruiters->isEmpty() ? 'warning' : 'info',
        );
    }

    private function newWork(RecruitmentRequisition $requisition): string
    {
        return StaffNotices::position($requisition).", {$this->openings($requisition)}, is open and assigned to you."
            .($requisition->closing_date !== null ? " It closes on {$requisition->closing_date->format('d M Y')}." : '');
    }

    private function openings(RecruitmentRequisition $requisition): string
    {
        return $requisition->openings.' '.str('opening')->plural((int) $requisition->openings);
    }

    /**
     * The recruiters, the managers responsible for it, the hiring manager and the requester.
     */
    private function team(RecruitmentRequisition $requisition): Collection
    {
        return $this->audience->employees([
            ...$requisition->recruiters()->pluck('employees.id'),
            $requisition->manager_id,
            $requisition->assistant_manager_id,
            $requisition->hiring_manager_id,
            $requisition->created_by,
        ]);
    }
}
