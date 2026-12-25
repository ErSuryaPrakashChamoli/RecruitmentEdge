<?php

namespace App\Services\SalaryApprovals;

use App\Enums\SalaryApprovalMove;
use App\Enums\SalaryApprovalStatus;
use App\Enums\SalaryApprovalStepStatus;
use App\Events\SalaryApprovalMoved;
use App\Models\AuditLog;
use App\Models\CandidateApplication;
use App\Models\OfferRevision;
use App\Models\SalaryApproval;
use App\Models\SalaryApprovalStep;
use App\Models\User;
use App\Services\Lifecycle\RowLock;
use App\Services\OfferPosition;
use App\Services\OfferService;
use App\Services\Salary\OfferSalary;
use Closure;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * The decisions on a salary that was sent for approval (owner's request, 2026-12-21): each level in its turn approves it
 * as it is, changes it and approves that, or sends it back. The change goes onto the offer at once, so the next level and
 * the recruiter see the salary as it stands. OfferService sends a salary here and takes the approved one to the candidate.
 */
final class SalaryApprovalService
{
    public function __construct(
        private readonly SalaryApprovals $approvals,
        private readonly OfferService $offers,
        private readonly OfferSalary $salary,
    ) {}

    /**
     * @param  array<string, mixed>  $pay  what this level wants instead, any of OfferedSalary::PAY; none to agree as it is
     *
     * @throws DomainException
     */
    public function approve(SalaryApprovalStep $step, User $actor, array $pay = [], ?string $remarks = null): SalaryApproval
    {
        return $this->decide($step, $actor, function (SalaryApproval $approval, SalaryApprovalStep $step) use ($actor, $pay, $remarks): SalaryApproval {
            $before = $approval->current();
            $salary = $pay === [] ? $before : $this->offers->changeProposedSalary($approval, $pay);
            $isChanged = ! $salary->isSameAs($before);
            // Sent before a consultant was kept to the consultants' structures (owner, 2026-12-25): never approved so.
            $position = OfferPosition::forTerms($approval->offer->candidateApplication, OfferRevision::termsOf($approval->revision ?? $approval->offer));

            if (($problem = $this->salary->wrongStructure($salary->breakup?->structureId, $position)) !== null) {
                throw new DomainException($problem);
            }

            if ($isChanged && blank($remarks)) {
                throw new DomainException('Say why you changed the salary, so that the recruiter and the next level know.');
            }

            $this->close($step, SalaryApprovalStepStatus::Approved, $actor, $remarks, $isChanged ? $salary : null);
            $next = $approval->steps->firstWhere('status', SalaryApprovalStepStatus::Upcoming);
            $next?->update(['status' => SalaryApprovalStepStatus::Pending]);

            $approval->update([
                'status' => $next === null ? SalaryApprovalStatus::Approved : SalaryApprovalStatus::Pending,
                ...($isChanged ? ['salary' => $salary->toArray()] : []),
            ]);

            if ($next === null && $approval->revision !== null) {
                $this->offers->approveRevision($approval->revision);
            }

            $this->record($approval, 'salary_approved_at_level', $actor, ['level' => $step->name, 'changed' => $isChanged, 'last_level' => $next === null]);
            SalaryApprovalMoved::dispatch($approval->id, $next === null ? SalaryApprovalMove::Approved : SalaryApprovalMove::WaitsAtLevel, $actor->id);

            return $approval;
        });
    }

    /**
     * The recruiter changes it and sends it again, which starts at the first level: what earlier levels agreed to was
     * another salary.
     */
    public function sendBack(SalaryApprovalStep $step, User $actor, string $reason): SalaryApproval
    {
        $reason = $this->reason($reason, 'Say why you send it back, so that the recruiter knows what to change.');

        return $this->decide($step, $actor, function (SalaryApproval $approval, SalaryApprovalStep $step) use ($actor, $reason): SalaryApproval {
            $this->close($step, SalaryApprovalStepStatus::SentBack, $actor, $reason);
            $this->approvals->close($approval, $reason, $actor->id, SalaryApprovalStatus::SentBack);

            $this->record($approval, 'salary_sent_back', $actor, ['level' => $step->name]);
            SalaryApprovalMoved::dispatch($approval->id, SalaryApprovalMove::SentBack, $actor->id);

            return $approval;
        });
    }

    /**
     * Whoever manages the offer wants another salary after all: before the last level decided, or after, as long as the
     * offer did not go out with it. It then needs approval again.
     */
    public function takeBack(SalaryApproval $approval, User $actor, string $reason): SalaryApproval
    {
        $reason = $this->reason($reason, 'Say why you take the salary back.');

        if (! $actor->can('sendForApproval', $approval->offer)) {
            throw new DomainException('You are not allowed to take this salary back.');
        }

        return DB::transaction(function () use ($approval, $actor, $reason): SalaryApproval {
            $approval = $this->locked($approval);

            match (true) {
                ! $approval->status->holdsTheSalary() => throw new DomainException('This request is '.strtolower($approval->status->label()).' already.'),
                $approval->status === SalaryApprovalStatus::Pending => null,
                $approval->revision !== null => throw new DomainException('The salary of this revision is approved. Cancel the revision if it should not go out.'),
                ! $approval->offer->termsAreEditable() => throw new DomainException('The offer went out with this salary already. Request a revision to change it.'),
                default => null,
            };

            $this->approvals->close($approval, $reason, $actor->id);
            $this->record($approval, 'salary_approval_taken_back', $actor);

            return $approval;
        });
    }

    /**
     * @param  Closure(SalaryApproval, SalaryApprovalStep): SalaryApproval  $decision
     */
    private function decide(SalaryApprovalStep $step, User $actor, Closure $decision): SalaryApproval
    {
        return DB::transaction(function () use ($step, $actor, $decision): SalaryApproval {
            $approval = $this->locked($step->approval);
            $current = $approval->currentStep();

            // Somebody else at this level was quicker, or this is the second click of a double click.
            if ($current === null || $current->id !== $step->id) {
                throw new DomainException($approval->status === SalaryApprovalStatus::Pending
                    ? "\"{$step->name}\" has decided on this salary already."
                    : 'This salary is not waiting for approval any more: it is '.strtolower($approval->status->label()).'.');
            }

            if (! $this->approvals->mayDecide($actor, $approval)) {
                throw new DomainException('This salary is not waiting for your approval.');
            }

            return $decision($approval, $current);
        });
    }

    /**
     * The request as it is now, with the application, the offer and its levels locked in the order every other change of an
     * offer locks them.
     */
    private function locked(SalaryApproval $approval): SalaryApproval
    {
        RowLock::key(CandidateApplication::class, $approval->offer->candidate_application_id);
        RowLock::fresh($approval->offer);
        RowLock::fresh($approval);

        return $approval->setRelation('steps', $approval->steps()->lockForUpdate()->get());
    }

    private function close(SalaryApprovalStep $step, SalaryApprovalStepStatus $as, User $actor, ?string $remarks, ?OfferedSalary $changedTo = null): void
    {
        $step->update([
            'status' => $as,
            'changed_salary' => $changedTo?->toArray(),
            'remarks' => filled($remarks) ? mb_substr(trim($remarks), 0, 500) : null,
            'decided_by' => $actor->id,
            'decided_at' => now(),
        ]);
    }

    private function reason(string $reason, string $missing): string
    {
        return trim($reason) !== '' ? trim($reason) : throw new DomainException($missing);
    }

    /**
     * Neither the amounts nor what was written about them: both are on the request itself, for those who may read it.
     *
     * @param  array<string, mixed>  $details
     */
    private function record(SalaryApproval $approval, string $action, User $actor, array $details = []): void
    {
        AuditLog::record($approval->offer, $action, null, ['approval_id' => $approval->id, 'revision' => $approval->revision?->revision, ...$details, 'by_user_id' => $actor->id]);
    }
}
