<?php

namespace App\Services\Openings;

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Enums\OpeningStep;
use App\Enums\RequisitionStatus;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\RecruitmentRequisition;
use App\Services\Lifecycle\RowLock;
use App\Services\NotificationDispatchService;
use DomainException;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Never more people than openings (owner, 2026-12-20): several recruiters work on one requisition, so each opening is one
 * place and a candidate takes it up from the moment they are selected. It is free again when they decline, are rejected,
 * drop out, do not join or are put on hold without an offer. The only place that decides it; StageTransitionService,
 * OfferService, CandidateJoiningService and ApplicationAssignmentService enforce it, and not even an override passes it:
 * to hire more people a manager raises the openings of the requisition.
 *
 * Every later step asks again, counting only who has come as far: where more candidates than openings were selected before
 * this rule existed, the first to get that far take the places.
 *
 * Whoever takes a place locks the requisition first, before the application, and before anything is read in that
 * transaction (lock()), so of two recruiters who go for the last place at once the second sees the first.
 */
class RequisitionOpenings
{
    public function __construct(private readonly NotificationDispatchService $notifications) {}

    /**
     * Keeps everybody else from taking a place on this requisition until the transaction ends.
     */
    public function lock(?int $requisitionId): void
    {
        RowLock::key(RecruitmentRequisition::class, $requisitionId);
    }

    public function summary(RecruitmentRequisition $requisition): OpeningsSummary
    {
        return $this->read($requisition->id, (int) $requisition->openings);
    }

    /**
     * Why no place is left for this candidate at this step, or null when there is one or they hold it already. Names
     * nobody: the Copilot passes a refusal on to the AI provider.
     */
    public function blocker(CandidateApplication $application, OpeningStep $step, ?int $requisitionId = null): ?string
    {
        return $this->refusal($application, $step, $requisitionId ?? (int) $application->requisition_id, latest: false);
    }

    /**
     * The same, decided on the latest committed state under the requisition's lock.
     *
     * @throws DomainException when every opening is taken
     */
    public function ensurePlace(CandidateApplication $application, OpeningStep $step, ?int $requisitionId = null): void
    {
        $requisitionId ??= (int) $application->requisition_id;
        $this->lock($requisitionId);

        if (($refusal = $this->refusal($application, $step, $requisitionId, latest: true)) !== null) {
            throw new DomainException($refusal);
        }
    }

    /**
     * Why nobody else needs to be interviewed for this requisition, or null: as many people have joined as it has openings.
     */
    public function filledBlocker(CandidateApplication $application): ?string
    {
        $requisition = $this->requisition((int) $application->requisition_id);

        return $requisition !== null && $this->summary($requisition)->isFilled()
            ? $this->allOf($requisition->openings, $requisition->code).' filled: '.OpeningStep::Joined->counted($requisition->openings).'. No more interviews can be scheduled for it. To hire more people, a manager raises the number of openings on the requisition first.'
            : null;
    }

    /**
     * Whether this candidate holds one of the places now.
     */
    public function holds(CandidateApplication $application): bool
    {
        return self::taking(CandidateApplication::query()->whereKey($application->getKey()))->exists();
    }

    /**
     * The applications that take up an opening. Joins the open offer and the joining, so select and count distinct
     * applications.
     *
     * @param  Builder<CandidateApplication>  $applications
     * @return Builder<CandidateApplication>
     */
    public static function taking(Builder $applications): Builder
    {
        $values = fn (array $cases): array => array_column($cases, 'value');

        return $applications
            ->leftJoin('offers', fn (JoinClause $join) => $join->on('offers.candidate_application_id', '=', 'candidate_applications.id')
                ->whereIn('offers.status', $values([OfferStatus::Draft, OfferStatus::Initiated, OfferStatus::Released, OfferStatus::Accepted])))
            ->leftJoin('candidate_joinings', 'candidate_joinings.candidate_application_id', '=', 'candidate_applications.id')
            ->where(fn (QueryBuilder $query) => $query
                ->where('candidate_joinings.status', JoiningStatus::Joined->value)
                ->orWhere(fn (QueryBuilder $selected) => $selected
                    ->where('candidate_applications.status', ApplicationStatus::Active->value)
                    ->whereIn('candidate_applications.current_stage', self::selectedOrLater()))
                // An offer keeps its place while the application is on hold: the candidate can still accept it.
                ->orWhere(fn (QueryBuilder $offered) => $offered
                    ->whereIn('candidate_applications.status', $values([ApplicationStatus::Active, ApplicationStatus::OnHold]))
                    ->whereNotNull('offers.id')
                    ->where(fn (QueryBuilder $joining) => $joining
                        ->whereNull('candidate_joinings.id')
                        ->orWhereIn('candidate_joinings.status', $values([JoiningStatus::Expected, JoiningStatus::Confirmed])))));
    }

    /**
     * Tells the other recruiters on the requisition when this candidate took its last place.
     */
    public function announceTaken(CandidateApplication $application, ?Employee $actor): void
    {
        $requisition = $this->requisition((int) $application->requisition_id);
        $summary = $requisition !== null ? $this->summary($requisition) : null;

        if ($summary === null || $summary->free() > 0) {
            return;
        }

        $this->alert(
            $requisition,
            $this->waitingRecruiterIds($requisition, $application, $actor),
            'All openings are taken',
            "{$this->name($requisition)}: {$this->allOf($requisition->openings)} taken ({$summary->text()}). Nobody else can be selected or offered the position until a place is free again. You will be told when that happens.",
            'warning',
        );
    }

    /**
     * Tells the other recruiters when every opening was taken and this candidate has just left one.
     */
    public function announceFreed(int $requisitionId, CandidateApplication $application, ?Employee $actor): void
    {
        $requisition = $this->requisition($requisitionId);

        if ($requisition !== null && $this->summary($requisition)->free() === 1) {
            $this->announcePlace($requisition, $this->waitingRecruiterIds($requisition, $application, $actor));
        }
    }

    /**
     * Tells every recruiter on the requisition that it has room again because its openings were raised.
     */
    public function announceRaised(RecruitmentRequisition $requisition, ?Employee $actor): void
    {
        $this->announcePlace($requisition, $this->waitingRecruiterIds($requisition, null, $actor));
    }

    /**
     * Tells everybody on the requisition when the last opening was filled, so that it is closed.
     */
    public function announceFilled(CandidateApplication $application, ?Employee $actor): void
    {
        $requisition = $this->requisition((int) $application->requisition_id);

        if ($requisition === null || $requisition->status === RequisitionStatus::Closed || ! $this->summary($requisition)->isFilled()) {
            return;
        }

        $this->alert(
            $requisition,
            $this->waitingRecruiterIds($requisition, null, $actor)->merge([$requisition->hiring_manager_id, $requisition->manager_id, $requisition->created_by]),
            'All openings are filled',
            "{$this->name($requisition)}: ".OpeningStep::Joined->counted($requisition->openings).'. Nobody else is needed, so no more interviews can be scheduled. Please close the requisition.',
            'success',
        );
    }

    /**
     * @param  Collection<int, int>  $employeeIds
     */
    private function announcePlace(RecruitmentRequisition $requisition, Collection $employeeIds): void
    {
        $free = $this->summary($requisition)->free();

        if ($free === 0 || $requisition->status !== RequisitionStatus::Open) {
            return;
        }

        $this->alert(
            $requisition,
            $employeeIds,
            $free === 1 ? 'An opening is free again' : "{$free} openings are free again",
            "{$this->name($requisition)}: {$free} of ".$requisition->openings.' '.str('opening')->plural($requisition->openings).' '.($free === 1 ? 'is' : 'are').' free. The next candidate who passed their interviews can be selected.',
            'info',
        );
    }

    private function refusal(CandidateApplication $application, OpeningStep $step, int $requisitionId, bool $latest): ?string
    {
        $requisition = $this->requisition($requisitionId, $latest);

        if ($requisition === null) {
            return null;
        }

        $others = $this->read($requisitionId, (int) $requisition->openings, $latest)->reached($step, $application->id);

        if ($others->free() > 0) {
            return null;
        }

        return $this->allOf($requisition->openings, $requisition->code)." taken: {$others->text()}. {$step->refusal()}"
            .($others->isFilled() ? '.' : ' until a place is free again: when a candidate declines, is rejected, drops out or is put on hold.')
            .' To hire more people, a manager raises the number of openings on the requisition first.';
    }

    /**
     * @param  bool  $latest  with a locking read, so that a transaction that began to read before another one committed
     *                        still counts what that one wrote
     */
    private function read(int $requisitionId, int $openings, bool $latest = false): OpeningsSummary
    {
        $holders = self::taking(CandidateApplication::query()->where('candidate_applications.requisition_id', $requisitionId))
            ->when($latest, fn (Builder $query) => $query->sharedLock())
            ->toBase()
            ->get(['candidate_applications.id', 'offers.status as offer_status', 'candidate_joinings.status as joining_status'])
            ->groupBy('id')
            ->map(fn (Collection $rows): OpeningStep => $rows->map($this->step(...))->sortByDesc(fn (OpeningStep $step): int => $step->value)->first());

        return new OpeningsSummary($openings, $holders);
    }

    private function step(object $row): OpeningStep
    {
        $joining = JoiningStatus::tryFrom((string) $row->joining_status);

        return match (true) {
            $joining === JoiningStatus::Joined => OpeningStep::Joined,
            in_array($joining, [JoiningStatus::NoShow, JoiningStatus::Dropout, JoiningStatus::Cancelled], true) => OpeningStep::Selected,
            default => match (OfferStatus::tryFrom((string) $row->offer_status)) {
                OfferStatus::Accepted => OpeningStep::Accepted,
                OfferStatus::Released => OpeningStep::Released,
                OfferStatus::Draft, OfferStatus::Initiated => OpeningStep::Offered,
                default => OpeningStep::Selected,
            },
        };
    }

    /**
     * @return list<string>
     */
    private static function selectedOrLater(): array
    {
        return array_values(array_map(
            fn (CandidateStage $stage): string => $stage->value,
            array_filter(CandidateStage::cases(), fn (CandidateStage $stage): bool => $stage->takesOpening()),
        ));
    }

    private function requisition(int $id, bool $latest = false): ?RecruitmentRequisition
    {
        return RecruitmentRequisition::query()->withTrashed()->when($latest, fn (Builder $query) => $query->lockForUpdate())->find($id);
    }

    /**
     * "The only opening of REQ-1 is" or "All 5 openings of REQ-1 are".
     */
    private function allOf(int $openings, ?string $code = null): string
    {
        $of = $code !== null ? " of {$code}" : '';

        return $openings === 1 ? "The only opening{$of} is" : "All {$openings} openings{$of} are";
    }

    private function name(RecruitmentRequisition $requisition): string
    {
        return $requisition->code.($requisition->designation !== null ? " ({$requisition->designation->name})" : '');
    }

    /**
     * The recruiters assigned to the requisition and those with a candidate still on the way to it.
     *
     * @return Collection<int, int>
     */
    private function waitingRecruiterIds(RecruitmentRequisition $requisition, ?CandidateApplication $except, ?Employee $actor): Collection
    {
        return $requisition->recruiters()->pluck('employees.id')
            ->merge($requisition->applications()->where('status', ApplicationStatus::Active->value)->whereNotIn('current_stage', self::selectedOrLater())->distinct()->pluck('recruiter_id'))
            ->diff([$except?->recruiter_id, $actor?->id])
            ->values();
    }

    /**
     * @param  Collection<int, int|null>  $employeeIds
     */
    private function alert(RecruitmentRequisition $requisition, Collection $employeeIds, string $title, string $body, string $color): void
    {
        DB::afterCommit(function () use ($requisition, $employeeIds, $title, $body, $color): void {
            $url = RecruitmentRequisitionResource::getUrl('view', ['record' => $requisition]);

            Employee::query()->with('user')->whereKey($employeeIds->filter()->unique()->values())->get()
                ->each(fn (Employee $employee) => $this->notifications->alert($employee->user, 'Requisitions', $title, $body, $color, $url));
        });
    }
}
