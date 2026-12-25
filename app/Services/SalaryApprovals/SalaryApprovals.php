<?php

namespace App\Services\SalaryApprovals;

use App\Enums\OfferRevisionStatus;
use App\Enums\OfferStatus;
use App\Enums\SalaryApprovalMove;
use App\Enums\SalaryApprovalStatus;
use App\Enums\SalaryApprovalStepStatus;
use App\Events\SalaryApprovalMoved;
use App\Models\AuditLog;
use App\Models\Offer;
use App\Models\OfferRevision;
use App\Models\SalaryApproval;
use App\Models\SalaryApprovalLevel;
use App\Models\SalaryApprovalStep;
use App\Models\SalaryStructure;
use App\Models\User;
use App\Services\HierarchyService;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Whether the salary of an offer was approved, and by whom it still has to be (owner's request, 2026-12-21): once a
 * candidate is selected, the whole salary goes through the levels the administrator set, and the offer goes out with
 * exactly the salary they approved. OfferService asks here before an offer moves on or its salary changes; the decisions
 * themselves are SalaryApprovalService's.
 */
class SalaryApprovals
{
    public function __construct(
        private readonly SalaryApprovalLevels $levels,
        private readonly HierarchyService $hierarchy,
    ) {}

    /**
     * Whether a salary has to be approved before it is offered.
     */
    public function areNeeded(): bool
    {
        return $this->levels->areSet();
    }

    /**
     * Sends the salary of an offer, or of a revision of it, to the first level. Called inside a transaction that holds the
     * offer's lock.
     *
     * @throws DomainException when it is not complete, proof of the candidate's pay is missing, or a level has nobody who may approve it
     */
    public function open(Offer $offer, ?OfferRevision $revision, User $requester, ?string $note = null): SalaryApproval
    {
        $levels = $this->levels->all();
        $salary = OfferedSalary::of($revision ?? $offer);

        if ($levels->isEmpty()) {
            throw new DomainException('Nobody has to approve salaries here, so there is nothing to send.');
        }

        self::ensureComplete($salary);

        $levels->each(fn (SalaryApprovalLevel $level) => $this->levels->approversOf($level, $offer->candidateApplication, $requester->id)->isNotEmpty()
            ?: throw new DomainException("Nobody else can approve this salary at \"{$level->name}\" ({$this->levels->describe($level)}). Ask your administrator to change that level under Salary Approval Levels."));

        SalaryProofs::ensureProvided($offer->candidateApplication->candidate);

        $approval = SalaryApproval::query()->create([
            'offer_id' => $offer->id,
            'offer_revision_id' => $revision?->id,
            'status' => SalaryApprovalStatus::Pending,
            'note' => filled($note) ? mb_substr(trim($note), 0, 1000) : null,
            'sent_salary' => $salary->toArray(),
            'salary' => $salary->toArray(),
            'requested_by' => $requester->id,
        ]);

        $levels->values()->each(fn (SalaryApprovalLevel $level, int $index) => $approval->steps()->create([
            'level_id' => $level->id,
            'position' => $index + 1,
            'name' => $level->name,
            'status' => $index === 0 ? SalaryApprovalStepStatus::Pending : SalaryApprovalStepStatus::Upcoming,
        ]));

        AuditLog::record($offer, 'salary_sent_for_approval', null, ['approval_id' => $approval->id, 'revision' => $revision?->revision, 'levels' => $levels->pluck('name')->all(), 'by_user_id' => $requester->id]);
        SalaryApprovalMoved::dispatch($approval->id, SalaryApprovalMove::WaitsAtLevel, $requester->id);
        $offer->unsetRelation('salaryApprovals');

        return $approval;
    }

    /**
     * The approvers see the whole salary, so it goes to them with its breakup wherever there is something to split it with.
     */
    public static function ensureComplete(OfferedSalary $salary): void
    {
        if ($salary->ctc <= 0) {
            throw new DomainException('The offer has no CTC. Enter the CTC for one year first.');
        }

        if ($salary->breakup === null && SalaryStructure::query()->where('is_active', true)->exists()) {
            throw new DomainException('This salary has no breakup yet, and the approvers see all of it. Choose a salary structure that splits this CTC first.');
        }
    }

    /**
     * The request that has the offer's salary now: with the approvers, or approved. None once it was sent or taken back.
     */
    public function holding(Offer $offer): ?SalaryApproval
    {
        $latest = $this->latest($offer);

        return $latest?->status->holdsTheSalary() ? $latest : null;
    }

    /**
     * Why this offer cannot go out yet, or null when its salary is approved or needs no approval.
     */
    public function blocker(Offer $offer): ?string
    {
        $latest = $this->latest($offer);

        return match ($latest?->status) {
            SalaryApprovalStatus::Pending => 'The salary of this offer is '.self::whereItWaits($latest).'. The offer can go to the candidate once it is approved.',
            SalaryApprovalStatus::Approved => $latest->current()->isSameAs(OfferedSalary::of($offer)) ? null : 'The salary of this offer is not the one that was approved. Send it for approval again.',
            SalaryApprovalStatus::SentBack => $this->areNeeded() ? 'The salary of this offer was sent back. Change it, then send it for approval again.' : null,
            default => $this->areNeeded() ? 'The salary of this offer has to be approved first. Send it for approval.' : null,
        };
    }

    /**
     * Whether "Release Offer" may be shown for this offer: its salary is approved, or it is initiated and needs no approval.
     * For lists, from what is loaded; OfferService decides on blocker().
     */
    public function letsRelease(Offer $offer): bool
    {
        return match ($offer->latestSalaryApproval()?->status) {
            SalaryApprovalStatus::Approved => $offer->termsAreEditable(),
            SalaryApprovalStatus::Pending => false,
            default => $offer->status === OfferStatus::Initiated && ! $this->areNeeded(),
        };
    }

    /**
     * The offers letsRelease() is true for, as a query.
     *
     * @param  Builder<Offer>  $query
     * @return Builder<Offer>
     */
    public function readyToRelease(Builder $query): Builder
    {
        $latestIs = fn (Builder $offer, SalaryApprovalStatus ...$statuses) => $offer->whereHas('salaryApprovals', fn (Builder $approval) => $approval
            ->whereNull('offer_revision_id')
            ->whereIn('salary_approvals.status', $statuses)
            ->whereNotExists(fn ($later) => $later->from('salary_approvals as later')->whereColumn('later.offer_id', 'salary_approvals.offer_id')->whereNull('later.offer_revision_id')->whereColumn('later.id', '>', 'salary_approvals.id')));

        return $query->whereIn('offers.status', [OfferStatus::Draft, OfferStatus::Initiated])->where(fn (Builder $either) => $either
            ->where(fn (Builder $approved) => $latestIs($approved, SalaryApprovalStatus::Approved))
            ->when(! $this->areNeeded(), fn (Builder $any) => $any->orWhere(fn (Builder $initiated) => $initiated
                ->where('offers.status', OfferStatus::Initiated)
                ->whereNot(fn (Builder $waiting) => $latestIs($waiting, SalaryApprovalStatus::Pending)))));
    }

    /**
     * "waiting for approval at level 2 of 3, Finance".
     */
    public static function whereItWaits(SalaryApproval $approval): string
    {
        $step = $approval->currentStep();

        return 'waiting for approval'.($step !== null ? " at level {$step->position} of {$approval->steps->count()}, {$step->name}" : '');
    }

    /**
     * What may be written onto an offer whose salary is with the approvers: everything but the salary.
     *
     * @param  array<string, mixed>  $terms  as they would be saved
     * @return array<string, mixed>
     *
     * @throws DomainException when they lead to another salary
     */
    public function withoutTheSalary(Offer $offer, SalaryApproval $held, array $terms): array
    {
        $wanted = OfferedSalary::fromArray([...$held->salary, ...Arr::only($terms, OfferedSalary::TERMS)]);

        if (! $wanted->isSameAs($held->current())) {
            throw new DomainException('The salary is with the approvers, so it cannot change now. Take it back first, then change it.');
        }

        return Arr::except($terms, OfferedSalary::TERMS);
    }

    /**
     * Ends the requests that are still on their way, because the offer itself has ended or was answered.
     */
    public function closeOpen(Offer $offer, string $reason, ?int $userId): void
    {
        SalaryApproval::query()->where('offer_id', $offer->id)->where('status', SalaryApprovalStatus::Pending)->lockForUpdate()->get()
            ->each(fn (SalaryApproval $approval) => $this->close($approval, $reason, $userId));
    }

    public function close(SalaryApproval $approval, string $reason, ?int $userId, SalaryApprovalStatus $as = SalaryApprovalStatus::Closed): void
    {
        $approval->update(['status' => $as, 'closed_by' => $userId, 'closed_at' => now(), 'close_reason' => mb_substr($reason, 0, 500)]);
        $approval->steps()->whereIn('status', [SalaryApprovalStepStatus::Pending, SalaryApprovalStepStatus::Upcoming])->get()
            ->each(fn (SalaryApprovalStep $step) => $step->update(['status' => SalaryApprovalStepStatus::Closed]));

        // The proposed terms go no further either.
        if ($approval->revision?->status === OfferRevisionStatus::AwaitingApproval) {
            $approval->revision->update(['status' => OfferRevisionStatus::Cancelled, 'decided_by' => $userId, 'decided_at' => now()]);
        }

        $approval->unsetRelation('steps');
        $approval->offer->unsetRelation('salaryApprovals');
    }

    /**
     * Who may decide on this salary now.
     *
     * @return Collection<int, User>
     */
    public function approversNow(SalaryApproval $approval): Collection
    {
        $level = $approval->currentStep()?->level;

        return $level !== null ? $this->levels->approversOf($level, $approval->offer->candidateApplication, $approval->requested_by) : collect();
    }

    public function mayDecide(User $user, SalaryApproval $approval): bool
    {
        $level = $approval->status === SalaryApprovalStatus::Pending ? $approval->currentStep()?->level : null;

        return $level !== null && $this->levels->isApproverOf($level, $approval->offer->candidateApplication, $approval->requested_by, $user);
    }

    /**
     * The salaries waiting for this person's decision.
     *
     * @return list<int>
     */
    public function waitingFor(User $user): array
    {
        // Asked for on every page, for the badge in the menu, so without the salaries themselves.
        return SalaryApproval::query()
            ->select(['id', 'tenant_id', 'offer_id', 'status', 'requested_by'])
            ->where('status', SalaryApprovalStatus::Pending)
            ->with([
                'steps:id,tenant_id,salary_approval_id,level_id,position,status',
                'steps.level',
                'offer:id,tenant_id,candidate_application_id',
                'offer.candidateApplication:id,tenant_id,recruiter_id',
            ])
            ->oldest('id')
            ->get()
            ->filter(fn (SalaryApproval $approval): bool => $this->mayDecide($user, $approval))
            ->map(fn (SalaryApproval $approval): int => $approval->id)
            ->values()
            ->all();
    }

    /**
     * Whether requests to approve a salary are any of this person's business, so that they find the page.
     */
    public function concern(User $user): bool
    {
        if ($this->readsAll($user)) {
            return $this->areNeeded() || SalaryApproval::query()->exists();
        }

        return $this->levels->mayComeTo($user) || $this->visibleTo(SalaryApproval::query(), $user)->exists();
    }

    /**
     * The requests a person may read, with every amount in them: those of the offers they manage where they may see pay,
     * those they sent or decided on, and those that wait for them.
     *
     * @param  Builder<SalaryApproval>  $query
     * @return Builder<SalaryApproval>
     */
    public function visibleTo(Builder $query, User $user): Builder
    {
        $visibleIds = $this->readsAll($user) ? $this->hierarchy->visibleEmployeeIdsFor($user) : collect();

        if ($visibleIds === null) {
            return $query;
        }

        return $query->where(fn (Builder $any) => $any
            ->whereHas('offer.candidateApplication', fn (Builder $application) => $application->whereIn('recruiter_id', $visibleIds))
            ->orWhere('salary_approvals.requested_by', $user->id)
            ->orWhereHas('steps', fn (Builder $step) => $step->where('decided_by', $user->id))
            ->orWhereIn('salary_approvals.id', $this->waitingFor($user)));
    }

    /**
     * Whether this person may read a request about the salary of one of the candidate's offers. Its approvers read with it
     * what the candidate's proofs of pay say (owner, 2026-12-25): CandidateDocumentPolicy, CandidateInformationSheetPolicy.
     */
    public function readsSalaryOfCandidate(User $user, int $candidateId): bool
    {
        return $this->readsSalaryWhere($user, fn (Builder $application) => $application->where('candidate_id', $candidateId));
    }

    /**
     * Whether this person may read a request about the salary of the offer of this application, beside which they read the
     * feedback of its interviews with the pay proposed there (InterviewPolicy::viewProposedPay()).
     */
    public function readsSalaryOfApplication(User $user, int $applicationId): bool
    {
        return $this->readsSalaryWhere($user, fn (Builder $application) => $application->whereKey($applicationId));
    }

    /**
     * @param  Closure(Builder): Builder  $application
     */
    private function readsSalaryWhere(User $user, Closure $application): bool
    {
        return $this->visibleTo(SalaryApproval::query()->whereHas('offer.candidateApplication', $application), $user)->exists();
    }

    /**
     * Whether this person reads the salaries of the candidates in their team, and not only what came to them.
     */
    private function readsAll(User $user): bool
    {
        return $user->can('offers.manage') && $user->can('compensation.view');
    }

    /**
     * The latest request about the salary the offer first goes out with; a revision has its own. Read anew, and inside a
     * transaction with a lock, so that a decision committed meanwhile counts.
     */
    private function latest(Offer $offer): ?SalaryApproval
    {
        return SalaryApproval::query()
            ->where('offer_id', $offer->id)
            ->whereNull('offer_revision_id')
            ->latest('id')
            ->when($offer->getConnection()->transactionLevel() > 0, fn (Builder $query) => $query->lockForUpdate())
            ->first();
    }
}
