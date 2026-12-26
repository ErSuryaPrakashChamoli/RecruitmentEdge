<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\EmploymentType;
use App\Enums\OfferLetterType;
use App\Enums\OfferRevisionStatus;
use App\Enums\OfferStatus;
use App\Enums\OpeningStep;
use App\Enums\SalaryApprovalStatus;
use App\Events\OfferAccepted;
use App\Events\OfferReleased;
use App\Events\OfferRevisionReleased;
use App\Events\OfferRevisionRequested;
use App\Events\OfferStatusChanged;
use App\Models\AuditLog;
use App\Models\CandidateApplication;
use App\Models\ConsultantCategory;
use App\Models\Employee;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Models\OfferRevision;
use App\Models\RecruitmentRejectionReason;
use App\Models\SalaryApproval;
use App\Models\SalaryStructure;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\Integrations\Humiq\HumiqLists;
use App\Services\Integrations\Humiq\HumiqOutbox;
use App\Services\Lifecycle\LifecycleGuard;
use App\Services\Lifecycle\RowLock;
use App\Services\Metrics\MetricPeriod;
use App\Services\Openings\RequisitionOpenings;
use App\Services\Salary\OfferSalary;
use App\Services\SalaryApprovals\OfferedSalary;
use App\Services\SalaryApprovals\SalaryApprovals;
use App\Services\SalaryApprovals\SalaryProofs;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The only code path allowed to change an offer's status. Every change is written atomically with
 * a permanent `offer_status_histories` row — offers are financially sensitive (Section 27/28) and
 * must never be silently overwritten. Phase 8.3: offers are raised only on eligible applications
 * (offerBlocker), released terms change only through audited revisions, and the model refuses any
 * other write to status, application or released terms. The pay figures always add up to one yearly
 * CTC (OfferCompensation), the figure HumIQ receives, and the salary breakup is always worked out here from that CTC
 * (Salary\OfferSalary), never taken from a form. There are never more offers than the requisition has openings: raising,
 * releasing and accepting one each ask RequisitionOpenings, which a transaction locks before the application.
 *
 * Where the administrator set levels of approval (SalaryApprovals; owner, 2026-12-21), the whole salary is approved before
 * the offer moves on from Draft: propose() makes the offer and sends its salary to the approvers, sendOut() takes it to the
 * candidate afterwards, with exactly what they approved.
 */
class OfferService
{
    /**
     * @var array<string, array<int, string>>
     */
    private const array ALLOWED_TRANSITIONS = [
        'draft' => ['initiated', 'withdrawn'],
        'initiated' => ['released', 'withdrawn'],
        'released' => ['accepted', 'rejected', 'expired', 'withdrawn'],
        'accepted' => [],
        'rejected' => [],
        'expired' => [],
        'withdrawn' => [],
    ];

    /**
     * Offer statuses that still hold the application: only one of these may exist at a time.
     *
     * @var array<int, OfferStatus>
     */
    public const array OPEN_STATUSES = [OfferStatus::Draft, OfferStatus::Initiated, OfferStatus::Released, OfferStatus::Accepted];

    /**
     * The remark on an application that closed because its offer was rejected.
     */
    public const string DECLINED_REMARK = 'Offer rejected';

    /**
     * What of the candidate is checked, and put right, while their offer is made.
     *
     * @var array<int, string>
     */
    public const array CANDIDATE_DETAILS = ['full_name', 'mobile', 'email'];

    public function __construct(
        private readonly StageTransitionService $stageTransitions,
        private readonly CandidateJoiningService $joinings,
        private readonly OfferLetterIssuanceService $letters,
        private readonly HumiqOutbox $humiq,
        private readonly HumiqCatalogues $humiqLists,
        private readonly OfferSalary $salary,
        private readonly RequisitionOpenings $openings,
        private readonly SalaryApprovals $approvals,
        private readonly OfferLetterDetails $letterDetails,
    ) {}

    /**
     * Phase 8.3 — the one offer-eligibility rule (Filament, service, Copilot, automation): the
     * application is active, has been Selected (or is further along the offer stages), has no
     * other offer still open, and the requisition has an opening left for it. Returns the reason an
     * offer cannot be raised, or null.
     */
    public function offerBlocker(CandidateApplication $application): ?string
    {
        return match (true) {
            $application->status !== ApplicationStatus::Active => "An offer can only be raised on an active application (this one is {$application->status->label()}).",
            $application->current_stage->order() < CandidateStage::Selected->order() => "An offer can only be raised once the candidate is Selected (currently {$application->current_stage->label()}).",
            $application->current_stage->order() >= CandidateStage::OfferAccepted->order() => 'This application already has an accepted offer.',
            $application->offers()->whereIn('status', array_map(fn (OfferStatus $status) => $status->value, self::OPEN_STATUSES))->exists() => 'This application already has an open offer — withdraw it or revise it instead.',
            default => $this->openings->blocker($application, OpeningStep::Offered),
        };
    }

    public function canRaiseOffer(CandidateApplication $application): bool
    {
        return $this->offerBlocker($application) === null;
    }

    /**
     * Applications an offer may be raised on, as a query (for pickers). Whether an opening is left is said on saving.
     *
     * @param  Builder<CandidateApplication>  $query
     * @return Builder<CandidateApplication>
     */
    public static function eligibleApplications(Builder $query): Builder
    {
        $stages = collect(CandidateStage::cases())
            ->filter(fn (CandidateStage $stage) => $stage->order() >= CandidateStage::Selected->order() && $stage->order() < CandidateStage::OfferAccepted->order())
            ->map(fn (CandidateStage $stage) => $stage->value)
            ->values()
            ->all();

        return $query->where('candidate_applications.status', ApplicationStatus::Active->value)
            ->whereIn('candidate_applications.current_stage', $stages)
            ->whereDoesntHave('offers', fn (Builder $offers) => $offers->whereIn('status', array_map(fn (OfferStatus $status) => $status->value, self::OPEN_STATUSES)));
    }

    /**
     * Creates an offer together with its initial (null -> status) history row, so the trail starts
     * at creation rather than at the first transition.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes, ?Employee $actor = null): Offer
    {
        $application = $this->applicationFor($attributes);

        if (($blocker = $this->offerBlocker($application)) !== null) {
            throw new DomainException($blocker);
        }

        return DB::transaction(function () use ($application, $attributes, $actor): Offer {
            $this->openings->lock($application->requisition_id);
            // Phase 8.9 (P89-DQ-006): two offers raised at once wait on the application's lock; the
            // second then sees the first and is refused by the same eligibility rule.
            RowLock::fresh($application);

            if (($blocker = $this->offerBlocker($application)) !== null) {
                throw new DomainException($blocker);
            }

            $this->openings->ensurePlace($application, OpeningStep::Offered);

            $attributes = self::withCleanHumiqPosition(self::forLetterType($attributes, new Offer));

            if (($attributes['status'] ?? OfferStatus::Draft) !== OfferStatus::Draft && $this->approvals->areNeeded()) {
                throw new DomainException('The salary of an offer has to be approved first, so a new offer starts as a draft.');
            }

            $this->checkHumiqChoices(new Offer, $attributes);
            $this->checkChoices(new Offer, $attributes);
            $this->checkLetterType(new Offer, $attributes);
            $this->checkWording(new Offer, $attributes, (bool) $actor?->user?->can('offer-letters.manage'));

            $offer = Offer::query()->create([
                ...$this->salary->settle(self::withCleanDetails($attributes), $application),
                'status' => $attributes['status'] ?? OfferStatus::Draft,
                'created_by' => $attributes['created_by'] ?? $actor?->id,
            ]);

            $offer->statusHistory()->create([
                'from_status' => null,
                'to_status' => $offer->status,
                'changed_by' => $actor?->id,
                'remarks' => 'Offer created',
            ]);

            return $offer;
        });
    }

    /**
     * "Raise offer": the offer is initiated as it is made, and the application's stage with it, so nobody marks either
     * by hand (owner, 2026-12-19).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function raise(array $attributes, ?Employee $actor = null): Offer
    {
        $requisitionId = $this->applicationFor($attributes)->requisition_id;

        return DB::transaction(function () use ($requisitionId, $attributes, $actor): Offer {
            $this->openings->lock($requisitionId);

            return $this->moveTo($this->create($attributes, $actor), OfferStatus::Initiated, $actor);
        });
    }

    /**
     * The candidate's name, mobile and email as the recruiter checked them against the candidate's papers while making the
     * offer, so that the letter says them right (owner, 2026-12-23). What differs is saved to the candidate, and only by
     * somebody who may change the candidate.
     *
     * @param  array<string, mixed>  $details  self::CANDIDATE_DETAILS
     */
    public function correctCandidate(CandidateApplication $application, array $details, User $actor): void
    {
        $candidate = $application->candidate()->firstOrFail();
        $typed = array_map(fn (mixed $value): string => trim((string) $value), array_intersect_key($details, array_flip(self::CANDIDATE_DETAILS)));
        $changes = array_filter($typed, fn (string $value, string $key): bool => $value !== '' && $value !== (string) $candidate->getAttribute($key), ARRAY_FILTER_USE_BOTH);

        if ($changes === []) {
            return;
        }

        if (! $actor->can('update', $candidate)) {
            throw new DomainException('You may not change this candidate\'s details. Ask whoever recruits them to put them right.');
        }

        if (isset($changes['mobile']) && ! PhoneNumber::isMobile($changes['mobile'])) {
            throw new DomainException(PhoneNumber::message());
        }

        if (isset($changes['email']) && filter_var($changes['email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new DomainException('The candidate\'s email address is not a valid one.');
        }

        $candidate->update([
            ...$changes,
            ...isset($changes['full_name']) ? ['full_name' => NameCase::person($changes['full_name'])] : [],
            ...isset($changes['mobile']) ? ['mobile' => PhoneNumber::stored($changes['mobile'])] : [],
        ]);
    }

    /**
     * "Send salary for approval" on a new offer: it stays a draft, and the candidate where they are, until the levels have
     * approved its salary.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>  $proofs  see sendForApproval()
     */
    public function propose(array $attributes, User $actor, ?string $note = null, array $proofs = []): Offer
    {
        $requisitionId = $this->applicationFor($attributes)->requisition_id;

        return DB::transaction(function () use ($requisitionId, $attributes, $actor, $note, $proofs): Offer {
            $this->openings->lock($requisitionId);
            $offer = $this->create($attributes, $actor->employee);
            $this->sendForApproval($offer, $actor, $note, $proofs);

            return $offer;
        });
    }

    /**
     * Sends the salary of an offer that did not go out yet to the first level, worked out with the structure and the rules
     * as they are now. From here on only the approvers change it. The papers that support it go with it, kept as the
     * candidate's documents; no salary goes without one (SalaryProofs).
     *
     * @param  list<array<string, mixed>>  $proofs  SalaryProofs::attach()
     */
    public function sendForApproval(Offer $offer, User $actor, ?string $note = null, array $proofs = []): SalaryApproval
    {
        if (! $actor->can('sendForApproval', $offer)) {
            throw new DomainException('You are not allowed to send this salary for approval.');
        }

        return DB::transaction(function () use ($offer, $actor, $note, $proofs): SalaryApproval {
            RowLock::key(CandidateApplication::class, $offer->candidate_application_id);
            RowLock::fresh($offer);

            if (! $offer->termsAreEditable()) {
                throw new DomainException("This offer is {$offer->status->label()}; its salary can only change through a revision.");
            }

            if (($held = $this->approvals->holding($offer)) !== null) {
                throw new DomainException($held->status === SalaryApprovalStatus::Approved ? 'The salary of this offer is approved already.' : 'The salary of this offer is '.SalaryApprovals::whereItWaits($held).' already.');
            }

            // Once approved, the offer cannot be changed any more, so what the letter needs is filled in before.
            if (($blocker = $this->letterDetails->blocker($offer)) !== null) {
                throw new DomainException("{$blocker} Fill them in first: the offer cannot be changed once its salary is approved.");
            }

            $offer->update(Arr::only($this->salary->settle($offer->only(OfferSalary::DEPENDS_ON), $offer->candidateApplication, $offer), OfferedSalary::TERMS));
            SalaryProofs::attach($offer, $proofs);

            return $this->approvals->open($offer, null, $actor, $note);
        });
    }

    /**
     * Adds papers to a salary that is with the approvers, who read them on the request at once. The salary stays as it is.
     *
     * @param  list<array<string, mixed>>  $proofs  SalaryProofs::attach()
     */
    public function addSalaryProofs(SalaryApproval $approval, User $actor, array $proofs): void
    {
        if (! $actor->can('addProofs', $approval)) {
            throw new DomainException('Documents can be added only while the salary is waiting for approval, by whoever manages the offer.');
        }

        if ($proofs === []) {
            throw new DomainException('Choose at least one document.');
        }

        DB::transaction(function () use ($approval, $actor, $proofs): void {
            SalaryProofs::attach($approval->offer, $proofs);
            AuditLog::record($approval->offer, 'salary_documents_added', null, ['approval_id' => $approval->id, 'documents' => count($proofs), 'by_user_id' => $actor->id]);
        });
    }

    /**
     * The pay an approver wants instead, written onto the offer or the revision they decide on. For SalaryApprovalService,
     * inside its transaction; whatever else is in $pay is ignored.
     *
     * @param  array<string, mixed>  $pay  any of OfferedSalary::PAY
     */
    public function changeProposedSalary(SalaryApproval $approval, array $pay): OfferedSalary
    {
        $pay = Arr::only($pay, OfferedSalary::PAY);
        $offer = $approval->offer;
        $proposal = $approval->revision ?? $offer;

        $this->checkChoices($proposal, $pay);
        $terms = $this->salary->settle($proposal instanceof OfferRevision ? [...OfferRevision::termsOf($proposal), ...$pay] : $pay, $offer->candidateApplication, $offer);
        $proposal->update(Arr::only($terms, OfferedSalary::TERMS));

        $salary = OfferedSalary::of($proposal);
        SalaryApprovals::ensureComplete($salary);

        return $salary;
    }

    /**
     * Every level approved the salary of a revision: it waits for its release now.
     */
    public function approveRevision(OfferRevision $revision): void
    {
        $revision->update(['status' => OfferRevisionStatus::Pending]);
    }

    /**
     * An offer whose salary is approved goes to the candidate, whether or not it was initiated before.
     *
     * @param  bool  $emailLink  false when whoever releases it sends the candidate the link themselves (owner, 2026-12-23)
     */
    public function sendOut(Offer $offer, ?Employee $actor = null, ?string $remarks = null, bool $emailLink = true): Offer
    {
        $requisitionId = $offer->candidateApplication->requisition_id;

        return DB::transaction(function () use ($offer, $actor, $remarks, $requisitionId, $emailLink): Offer {
            $this->openings->lock($requisitionId);
            RowLock::key(CandidateApplication::class, $offer->candidate_application_id);
            RowLock::fresh($offer);

            if ($offer->status === OfferStatus::Draft) {
                $this->moveTo($offer, OfferStatus::Initiated, $actor);
            }

            return $this->moveTo($offer, OfferStatus::Released, $actor, $remarks, emailLink: $emailLink);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function applicationFor(array $attributes): CandidateApplication
    {
        return CandidateApplication::query()->find($attributes['candidate_application_id'] ?? null)
            ?? throw new DomainException('Choose the application this offer is for.');
    }

    public function moveTo(
        Offer $offer,
        OfferStatus $to,
        ?Employee $actor = null,
        ?string $remarks = null,
        ?RecruitmentRejectionReason $rejectionReason = null,
        bool $emailLink = true,
    ): Offer {
        if ($to === OfferStatus::Released && ! $this->canRelease($actor) && ! ($offer->hasApprovedSalary() && $actor?->user?->can('release', $offer))) {
            throw new DomainException('Releasing an offer requires the offers.release permission.');
        }

        if ($to === OfferStatus::Rejected && $rejectionReason === null) {
            throw new DomainException('A rejection reason is required to reject an offer.');
        }

        $openingStep = match ($to) {
            OfferStatus::Released => OpeningStep::Released,
            OfferStatus::Accepted => OpeningStep::Accepted,
            default => null,
        };
        $requisitionId = $openingStep !== null ? $offer->candidateApplication->requisition_id : null;

        return DB::transaction(fn (): Offer => LifecycleGuard::allow(function () use ($offer, $to, $actor, $remarks, $rejectionReason, $openingStep, $requisitionId, $emailLink): Offer {
            $this->openings->lock($requisitionId);
            // Phase 8.7 (D8.7-005): decide on the offer's current status under its row lock, so two
            // concurrent moves (a double click, the candidate portal and a recruiter) cannot both
            // pass the transition check. Phase 8.9: the application is locked first (one lock order
            // with the closure cascade, P89-PERF-021) and the offer is read from its locking read,
            // never a snapshot (RowLock).
            RowLock::key(CandidateApplication::class, $offer->candidate_application_id);
            RowLock::fresh($offer);
            $from = $offer->status;

            if (! in_array($to->value, self::ALLOWED_TRANSITIONS[$from->value], true)) {
                throw new DomainException("Cannot move an offer from {$from->label()} to {$to->label()}.");
            }

            if ($openingStep !== null) {
                $this->openings->ensurePlace($offer->candidateApplication, $openingStep);
            }

            $goesOut = in_array($to, [OfferStatus::Initiated, OfferStatus::Released], true);

            if ($goesOut && ($blocker = $this->approvals->blocker($offer)) !== null) {
                throw new DomainException($blocker);
            }

            if ($to === OfferStatus::Released && ($blocker = OfferCompensation::blocker($offer)) !== null) {
                throw new DomainException("{$blocker} Open the offer, check the pay and save it before releasing it.");
            }

            if ($to === OfferStatus::Released && ($blocker = $this->letterDetails->blocker($offer)) !== null) {
                throw new DomainException($blocker.($offer->isLockedByApproval()
                    ? ' Use "Change approved salary", fill them in and send the salary for approval again.'
                    : ' Open the offer and fill them in before releasing it.'));
            }

            // An approved salary goes out as it was approved.
            if ($to === OfferStatus::Released && $this->approvals->holding($offer) === null) {
                // Worked out once more with the structure and the rules as they are now; from here on it stays.
                $offer->fill(Arr::only($this->salary->settle($offer->only(OfferSalary::DEPENDS_ON), $offer->candidateApplication, $offer), ['offered_ctc', 'variable_salary', 'fixed_salary', 'salary_options', 'salary_breakup']));
            }

            $offer->forceFill([
                'status' => $to,
                'accepted_at' => $to === OfferStatus::Accepted ? now() : $offer->accepted_at,
            ])->save();

            $offer->statusHistory()->create([
                'from_status' => $from,
                'to_status' => $to,
                'changed_by' => $actor?->id,
                'remarks' => $remarks,
            ]);

            if (! $goesOut) {
                $this->approvals->closeOpen($offer, "The offer is {$to->label()}.", $actor?->user?->id);
            }

            $this->syncApplicationStage($offer, $to, $actor, $rejectionReason);

            if ($to === OfferStatus::Accepted) {
                // Phase 8.3: the joining record is part of the acceptance, in the same transaction;
                // any other offer still open on the application is withdrawn.
                $this->joinings->createForAcceptedOffer($offer);
                $this->withdrawOtherOpenOffers($offer, $actor);
                OfferAccepted::dispatch($offer);
            }

            if ($to === OfferStatus::Released) {
                // Phase 8.6 (D8.6-010): the letter is issued with the release and served from storage.
                $this->letters->issue($offer, null, $actor?->id);
                OfferReleased::dispatch($offer, $emailLink);
            }

            // The HumIQ outbox event commits with this move (or not at all); recording never fails the move.
            $this->humiq->offerMoved($offer, $from, $to);

            OfferStatusChanged::dispatch($offer, $from, $to, $actor, $remarks);

            return $offer;
        }));
    }

    /**
     * Phase 8.9 (P89-DQ-004): the only direct edit of an offer's own fields — the edit page and the
     * letter wording actions. Decided on the offer's latest committed status under its row lock, so an
     * edit loaded while the offer was a Draft can never land after it was released (its letter and
     * hash already issued); released terms change only through requestRevision()/releaseRevision().
     * What is chosen for HumIQ (Offer::HUMIQ) is no term: HumIQ hears of a change once the offer is released.
     * The letter's own wording changes only with an actor who may write it (OfferPolicy::customizeLetter).
     * While the salary is with the approvers it stays as it is and the rest may still change; once it is approved nothing
     * on the offer changes until it is released, or the approval is ended with takeBack().
     *
     * @param  array<string, mixed>  $attributes
     */
    public function updateTerms(Offer $offer, array $attributes, ?User $actor = null): Offer
    {
        return DB::transaction(function () use ($offer, $attributes, $actor): Offer {
            RowLock::key(CandidateApplication::class, $offer->candidate_application_id);
            RowLock::fresh($offer);

            if ($offer->termsAreEditable() && $this->approvals->holding($offer)?->status === SalaryApprovalStatus::Approved) {
                throw new DomainException('The salary was approved, so nothing on this offer can change. Use "Change approved salary" if something has to be different: it then needs approval again.');
            }

            $attributes = self::withCleanHumiqPosition(self::forLetterType($attributes, $offer));
            $changesTerms = array_intersect(array_keys($attributes), Offer::TERMS) !== [];

            if ($changesTerms && ! $offer->termsAreEditable()) {
                throw new DomainException("This offer is {$offer->status->label()}; its terms can only change through a revision.");
            }

            $this->checkHumiqChoices($offer, $attributes);
            $this->checkChoices($offer, $attributes);
            $this->checkLetterType($offer, $attributes);
            $this->checkWording($offer, $attributes, (bool) $actor?->can('customizeLetter', $offer));
            // A grade chosen for HumIQ is no term, but a salary structure can go by it.
            $mayChangePay = $changesTerms || ($offer->termsAreEditable() && array_intersect_key($attributes, Offer::HUMIQ) !== []);
            $held = $mayChangePay ? $this->approvals->holding($offer) : null;

            // What was not touched is not worked out again: the structure or a rule may have changed since the approval.
            if ($held !== null && $this->salary->changesNothing($offer, $attributes)) {
                $attributes = Arr::except($attributes, [...OfferSalary::DEPENDS_ON, 'fixed_salary', 'salary_breakup']);
            }

            $attributes = $this->salary->settle(self::withCleanDetails($attributes), $offer->candidateApplication, $offer);
            $offer->update($held !== null ? $this->approvals->withoutTheSalary($offer, $held, $attributes) : $attributes);

            if ($offer->wasChanged([...array_keys(Offer::HUMIQ), ...Offer::HAND_OVER]) && in_array($offer->status, [OfferStatus::Released, OfferStatus::Accepted], true)) {
                $this->humiq->offerRevised($offer);
            }

            return $offer;
        });
    }

    /**
     * A company, grade, level or salary structure newly chosen for HumIQ must be one HumIQ offers.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function checkHumiqChoices(Offer $offer, array $attributes): void
    {
        $chosen = [
            ...array_map(fn (string $column): mixed => $attributes[$column] ?? null, array_flip(Offer::HUMIQ)),
            ...array_intersect_key((array) ($attributes['humiq_position'] ?? []), HumiqLists::ON_JOINING),
        ];
        $before = [...array_map(fn (string $column): mixed => $offer->getAttribute($column), array_flip(Offer::HUMIQ)), ...(array) $offer->humiq_position];

        foreach ($chosen as $list => $code) {
            if (filled($code) && (string) $code !== (string) ($before[$list] ?? '') && $this->humiqLists->lists()?->entry($list, (string) $code) === null) {
                throw new DomainException('HumIQ does not offer the '.strtolower(HumiqLists::LABELS[$list])." {$code}: choose one from its lists.");
            }
        }
    }

    /**
     * HumIQ's lists chosen for the hand-over (Offer::HAND_OVER), as they are worth keeping: known lists with a code.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private static function withCleanHumiqPosition(array $attributes): array
    {
        if (! array_key_exists('humiq_position', $attributes)) {
            return $attributes;
        }

        $chosen = array_map(strval(...), array_filter(array_intersect_key((array) $attributes['humiq_position'], HumiqLists::ON_JOINING), filled(...)));

        return [...$attributes, 'humiq_position' => $chosen !== [] ? $chosen : null];
    }

    /**
     * A salary structure or offer letter newly chosen must be one in use.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function checkChoices(Offer|OfferRevision $offer, array $attributes): void
    {
        foreach (['salary_structure_id' => [SalaryStructure::class, 'salary structure'], 'offer_letter_template_id' => [OfferLetterTemplate::class, 'offer letter'], 'consultant_category_id' => [ConsultantCategory::class, 'category']] as $column => [$model, $name]) {
            $chosen = $attributes[$column] ?? null;

            if (filled($chosen) && (int) $chosen !== (int) $offer->getAttribute($column) && ! $model::query()->whereKey($chosen)->where('is_active', true)->exists()) {
                throw new DomainException("This {$name} is not in use any more: choose another one.");
            }
        }
    }

    /**
     * An offer goes out with a letter of its own type: an employment offer letter, or a consultant's engagement letter.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function checkLetterType(Offer|OfferRevision $offer, array $attributes): void
    {
        $holder = $offer instanceof OfferRevision ? $offer->offer : $offer;
        $type = OfferLetterType::of($attributes['letter_type'] ?? $holder?->letter_type);
        $chosen = array_key_exists('offer_letter_template_id', $attributes) ? $attributes['offer_letter_template_id'] : $offer->offer_letter_template_id;
        $letter = filled($chosen) ? OfferLetterTemplate::query()->find($chosen) : null;

        if ($letter !== null && $letter->letter_type !== $type) {
            throw new DomainException("\"{$letter->name}\" is ".self::aLetterOf($letter->letter_type).'. Choose '.self::aLetterOf($type).' for this offer.');
        }
    }

    private static function aLetterOf(OfferLetterType $type): string
    {
        return ($type === OfferLetterType::Employment ? 'an ' : 'a ').mb_strtolower($type->label());
    }

    /**
     * The terms as an offer of its type keeps them, while they may still change: a consultant has the employment type
     * Consultant (owner, 2026-12-23), and is paid by a salary structure as an employee is (owner, 2026-12-24).
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private static function forLetterType(array $attributes, Offer $offer): array
    {
        $type = array_key_exists('letter_type', $attributes) ? OfferLetterType::of($attributes['letter_type']) : ($offer->letter_type ?? OfferLetterType::Employment);
        $mayChange = ! $offer->exists || $offer->termsAreEditable();

        $employmentType = $attributes['employment_type'] ?? $offer->employment_type;

        return match (true) {
            ! $mayChange => $attributes,
            $type === OfferLetterType::Consultant => [...$attributes, 'letter_type' => $type, 'employment_type' => EmploymentType::Consultant],
            // An offer that was a consultant's goes back to the requisition's type.
            EmploymentType::tryFrom($employmentType instanceof EmploymentType ? $employmentType->value : (string) $employmentType) === EmploymentType::Consultant => [...$attributes, 'letter_type' => $type, 'employment_type' => null],
            default => [...$attributes, 'letter_type' => $type],
        };
    }

    /**
     * Own wording for the letter is written, changed or discarded only by who may customise it; others choose a letter.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function checkWording(Offer $offer, array $attributes, bool $mayCustomize): void
    {
        if (! $mayCustomize && array_key_exists('offer_letter_body', $attributes) && $attributes['offer_letter_body'] !== $offer->offer_letter_body) {
            throw new DomainException('Only someone who manages the offer letters can change their wording. Choose one of the approved letters instead.');
        }
    }

    /**
     * What the letter names (OfferLetterDetails), as it is worth keeping.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private static function withCleanDetails(array $attributes): array
    {
        return array_key_exists('letter_details', $attributes)
            ? [...$attributes, 'letter_details' => OfferLetterDetails::clean($attributes['letter_details'])]
            : $attributes;
    }

    /**
     * Revised terms come with a letter of their own, which has no blanks either.
     *
     * @param  array<string, mixed>  $terms  as OfferRevision::termsOf() gives them
     */
    private function ensureLetterIsComplete(Offer $offer, array $terms): void
    {
        $revised = (new Offer)->setRawAttributes($offer->getAttributes())->forceFill($terms);

        if (($blocker = $this->letterDetails->blocker($revised)) !== null) {
            throw new DomainException("{$blocker} Fill them in with the revision.");
        }
    }

    /**
     * Phase 8.3: withdraws every open offer of an application (the application closed — rejection
     * or dropout). Idempotent: already-closed offers are left alone. Returns how many were withdrawn.
     */
    public function withdrawOpenOffers(CandidateApplication $application, ?Employee $actor, string $remarks): int
    {
        return $application->offers()
            ->whereIn('status', [OfferStatus::Draft->value, OfferStatus::Initiated->value, OfferStatus::Released->value])
            ->get()
            ->each(fn (Offer $offer) => $this->moveTo($offer, OfferStatus::Withdrawn, $actor, $remarks))
            ->count();
    }

    /**
     * Phase 8.3: a released offer's terms change only through a revision. Records the terms in
     * force as revision 1 the first time, then a pending revision with the proposed terms and the
     * reason. Nothing on the offer changes until the revision is released.
     *
     * @param  array<string, mixed>  $terms  any of OfferRevision::TERMS
     */
    public function requestRevision(Offer $offer, array $terms, string $reason, User $actor): OfferRevision
    {
        $reason = trim($reason);

        if (! $actor->can('update', $offer)) {
            throw new DomainException('You are not allowed to revise this offer.');
        }

        if ($reason === '') {
            throw new DomainException('A reason is required to revise an offer.');
        }

        return DB::transaction(function () use ($offer, $terms, $reason, $actor): OfferRevision {
            RowLock::key(CandidateApplication::class, $offer->candidate_application_id);
            RowLock::fresh($offer);

            if ($offer->status !== OfferStatus::Released) {
                throw new DomainException("Only a released offer can be revised (this one is {$offer->status->label()}). Edit a draft directly; an accepted offer is final.");
            }

            if (($open = $offer->revisions()->whereIn('status', OfferRevisionStatus::open())->first()) !== null) {
                throw new DomainException($open->status === OfferRevisionStatus::Pending
                    ? 'A revision of this offer is already awaiting release. Use "Release revision" on the offer in the Offers list, or cancel it under Revisions before you request another.'
                    : 'A revision of this offer is already waiting for approval of its salary.');
            }

            $this->checkChoices($offer, $terms);
            $this->checkLetterType($offer, $terms);
            $this->checkWording($offer, $terms, $actor->can('customizeLetter', $offer));
            $terms = $this->salary->settle(self::withCleanDetails($terms), $offer->candidateApplication, $offer);
            $inForce = OfferRevision::termsOf($offer);

            if ($offer->revisions()->doesntExist()) {
                $offer->revisions()->create([
                    ...$inForce,
                    'revision' => 1,
                    'status' => OfferRevisionStatus::Released,
                    'reason' => 'Terms as originally released',
                    'decided_at' => $offer->statusHistory()->where('to_status', OfferStatus::Released->value)->latest('id')->value('created_at'),
                ]);
            }

            $proposed = [...$inForce, ...Arr::only($terms, OfferRevision::TERMS)];
            $this->ensureLetterIsComplete($offer, $proposed);
            // A new date or letter needs no approval; another salary does.
            $needsApproval = $this->approvals->areNeeded() && ! OfferedSalary::fromArray($proposed)->isSameAs(OfferedSalary::of($offer));

            $revision = $offer->revisions()->create([
                ...$proposed,
                'revision' => (int) $offer->revisions()->max('revision') + 1,
                'status' => $needsApproval ? OfferRevisionStatus::AwaitingApproval : OfferRevisionStatus::Pending,
                'reason' => mb_substr($reason, 0, 255),
                'requested_by' => $actor->id,
            ]);

            AuditLog::record($offer, 'offer_revision_requested', null, [
                'revision' => $revision->revision, 'changed_terms' => OfferRevision::differences($inForce, OfferRevision::termsOf($revision->fresh())), 'reason' => $revision->reason, 'by_user_id' => $actor->id,
            ]);

            $needsApproval
                ? $this->approvals->open($offer, $revision, $actor, $reason)
                : OfferRevisionRequested::dispatch($offer->id, $revision->id, $actor->id);

            return $revision;
        });
    }

    /**
     * Releases a pending revision — the approval step, needing offers.release like the original
     * release. The revised terms become the offer's terms; the previous release is kept as a
     * superseded revision. The offer stays Released and awaits the candidate's answer again.
     */
    public function releaseRevision(OfferRevision $revision, User $actor, ?string $remarks = null, bool $emailLink = true): OfferRevision
    {
        $offer = $revision->offer;

        if (! $actor->can('release', $offer)) {
            throw new DomainException('Releasing a revised offer requires the offers.release permission.');
        }

        return DB::transaction(fn (): OfferRevision => LifecycleGuard::allow(function () use ($revision, $offer, $actor, $remarks, $emailLink): OfferRevision {
            // Phase 8.9 (P89-DQ-004): lock the offer (after its application) and decide on its latest
            // committed status — an acceptance that commits while this release waits is seen here, so
            // revised terms and a new letter are never written onto an accepted offer.
            RowLock::key(CandidateApplication::class, $offer->candidate_application_id);
            RowLock::fresh($offer);
            $current = OfferRevision::query()->whereKey($revision->id)->lockForUpdate()->firstOrFail();

            if ($current->status !== OfferRevisionStatus::Pending) {
                throw new DomainException($current->status === OfferRevisionStatus::AwaitingApproval
                    ? 'The salary of this revision has to be approved first.'
                    : "This revision is already {$current->status->label()}.");
            }

            if ($offer->status !== OfferStatus::Released) {
                throw new DomainException("The offer is no longer released (it is {$offer->status->label()}); cancel this revision instead.");
            }

            $terms = OfferRevision::termsOf($current);
            $this->ensureLetterIsComplete($offer, $terms);
            $changed = OfferRevision::differences(OfferRevision::termsOf($offer), $terms);

            // One asked for before the administrator set the levels has not been through them.
            if ($this->approvals->areNeeded() && ! OfferedSalary::of($current)->isSameAs(OfferedSalary::of($offer)) && $current->salaryApproval?->status !== SalaryApprovalStatus::Approved) {
                throw new DomainException('The salary of this revision was never approved. Cancel it and request it again, so that it goes to the approvers.');
            }

            $offer->revisions()->where('status', OfferRevisionStatus::Released->value)->get()
                ->each(fn (OfferRevision $previous) => $previous->update(['status' => OfferRevisionStatus::Superseded]));
            $offer->forceFill($terms)->save();
            $current->update(['status' => OfferRevisionStatus::Released, 'decided_by' => $actor->id, 'decided_at' => now()]);

            $offer->statusHistory()->create([
                'from_status' => OfferStatus::Released,
                'to_status' => OfferStatus::Released,
                'changed_by' => $actor->employee_id,
                'remarks' => "Revision {$current->revision} released: {$current->reason}".(filled($remarks) ? " — {$remarks}" : ''),
            ]);

            $this->letters->issue($offer->refresh(), $current, $actor->employee_id);

            AuditLog::record($offer, 'offer_revision_released', ['revision' => $current->revision - 1], [
                'revision' => $current->revision, 'changed_terms' => $changed, 'by_user_id' => $actor->id,
            ]);

            $this->humiq->offerRevised($offer);

            OfferRevisionReleased::dispatch($offer->id, $current->id, $current->revision, $actor->id, $emailLink);

            return $current;
        }));
    }

    public function cancelRevision(OfferRevision $revision, User $actor, string $reason): OfferRevision
    {
        if (! $actor->can('update', $revision->offer)) {
            throw new DomainException('You are not allowed to cancel this revision.');
        }

        if (trim($reason) === '') {
            throw new DomainException('A reason is required to cancel a revision.');
        }

        return DB::transaction(function () use ($revision, $actor, $reason): OfferRevision {
            RowLock::key(CandidateApplication::class, $revision->offer->candidate_application_id);
            RowLock::key(Offer::class, $revision->offer_id);
            $current = OfferRevision::query()->whereKey($revision->id)->lockForUpdate()->firstOrFail();

            if (! in_array($current->status, OfferRevisionStatus::open(), true)) {
                throw new DomainException("This revision is already {$current->status->label()}.");
            }

            $current->update(['status' => OfferRevisionStatus::Cancelled, 'decided_by' => $actor->id, 'decided_at' => now()]);

            if ($current->salaryApproval?->status === SalaryApprovalStatus::Pending) {
                $this->approvals->close($current->salaryApproval, trim($reason), $actor->id);
            }

            AuditLog::record($current->offer, 'offer_revision_cancelled', null, ['revision' => $current->revision, 'reason' => mb_substr(trim($reason), 0, 255), 'by_user_id' => $actor->id]);

            return $current;
        });
    }

    private function withdrawOtherOpenOffers(Offer $accepted, ?Employee $actor): void
    {
        Offer::query()
            ->where('candidate_application_id', $accepted->candidate_application_id)
            ->whereKeyNot($accepted->id)
            ->whereIn('status', [OfferStatus::Draft->value, OfferStatus::Initiated->value, OfferStatus::Released->value])
            ->get()
            ->each(fn (Offer $other) => $this->moveTo($other, OfferStatus::Withdrawn, $actor, "Withdrawn: offer {$accepted->offer_code} was accepted"));
    }

    /**
     * Released offers whose validity (`offer_expiry`) ended before today are moved to Expired
     * through the normal transition path, so each one gets its own history row.
     */
    public function expireLapsedOffers(): int
    {
        $lapsed = Offer::query()
            ->where('status', OfferStatus::Released)
            ->whereNotNull('offer_expiry')
            ->whereDate('offer_expiry', '<', MetricPeriod::now()->toDateString())
            ->get();

        // Phase 8.7 (D8.7-011): one offer that cannot expire never stops the others.
        $expired = 0;

        foreach ($lapsed as $offer) {
            try {
                $this->moveTo($offer, OfferStatus::Expired, remarks: 'Offer validity lapsed');
                $expired++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $expired;
    }

    /**
     * Releasing is a separate, higher-trust permission than managing offers (Section 27).
     */
    public function canRelease(?Employee $actor): bool
    {
        return (bool) $actor?->user?->can('offers.release');
    }

    /**
     * @return array<int, OfferStatus>
     */
    public function allowedNextStatuses(Offer $offer): array
    {
        return array_map(OfferStatus::from(...), self::ALLOWED_TRANSITIONS[$offer->status->value]);
    }

    private function syncApplicationStage(Offer $offer, OfferStatus $to, ?Employee $actor, ?RecruitmentRejectionReason $rejectionReason): void
    {
        $application = $offer->candidateApplication;
        RowLock::fresh($application);

        match ($to) {
            // An offer raised after one that lapsed or was withdrawn finds the candidate at Offer Released already.
            OfferStatus::Initiated => $application->current_stage->order() <= CandidateStage::OfferInitiated->order()
                ? $this->stageTransitions->transitionTo($application, CandidateStage::OfferInitiated, $actor)
                : null,
            OfferStatus::Released => $this->stageTransitions->transitionTo($application, CandidateStage::OfferReleased, $actor),
            OfferStatus::Accepted => $this->stageTransitions->transitionTo($application, CandidateStage::OfferAccepted, $actor),
            OfferStatus::Rejected => $this->stageTransitions->reject($application, $rejectionReason, $actor, self::DECLINED_REMARK),
            default => null,
        };
    }
}
