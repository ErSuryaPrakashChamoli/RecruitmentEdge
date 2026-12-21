<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\DocumentationStatus;
use App\Enums\FollowupStatus;
use App\Enums\IncentiveCalculationStatus;
use App\Enums\InterviewStatus;
use App\Enums\JoiningStatus;
use App\Enums\OfferRevisionStatus;
use App\Enums\OfferStatus;
use App\Enums\ReferralStatus;
use App\Enums\RequisitionStatus;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\EmployeeReferrals\EmployeeReferralResource;
use App\Filament\Resources\Interviews\InterviewResource;
use App\Filament\Resources\Interviews\Tables\InterviewsTable;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\RecruiterActions\RecruiterActionResource;
use App\Filament\Resources\RecruiterIncentiveCalculations\RecruiterIncentiveCalculationResource;
use App\Filament\Resources\RecruitmentFollowups\RecruitmentFollowupResource;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Filament\Resources\SalaryApprovals\SalaryApprovalResource;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\EmployeeReferral;
use App\Models\Interview;
use App\Models\Offer;
use App\Models\RecruiterAction;
use App\Models\RecruiterIncentiveCalculation;
use App\Models\RecruitmentFollowup;
use App\Models\RecruitmentRequisition;
use App\Models\RecruitmentSetting;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqCorrections;
use App\Services\Metrics\MetricPeriod;
use App\Services\SalaryApprovals\SalaryApprovals;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Turns real pending-work records into a single prioritized queue (never a static/fake to-do
 * list). Every row is a live count over an existing table, and carries a URL into the resource
 * that already manages that record type — the Action Center does not introduce a parallel view.
 * Thresholds come from RecruitmentSetting (offer_expiry_alert_days, vacancy_ageing_alert_days,
 * candidate_stall_days) rather than being hard-coded.
 */
class RecruitmentActionCenterService
{
    /**
     * Upcoming interviews starting within this many days that are still not confirmed.
     */
    public const int UNCONFIRMED_INTERVIEW_WINDOW_DAYS = 2;

    public const string REQUISITIONS_TO_APPROVE = 'requisitions_to_approve';

    public const string SALARIES_TO_APPROVE = 'salaries_to_approve';

    public const string OFFERS_TO_RELEASE = 'offers_to_release';

    public const string REVISIONS_TO_RELEASE = 'offer_revisions_to_release';

    public const string INCENTIVES_TO_APPROVE = 'incentives_to_approve';

    public const string INCENTIVES_TO_PAY = 'incentives_to_pay';

    public const string REFERRALS_TO_REVIEW = 'referrals_to_review';

    public const string FEEDBACK_TO_GIVE = 'interview_feedback_to_give';

    public const string JOINING_DETAILS_TO_VERIFY = 'joining_details_to_verify';

    /**
     * The items that wait for a decision of the person themselves.
     *
     * @var list<string>
     */
    public const array DECISIONS = [
        self::REQUISITIONS_TO_APPROVE, self::SALARIES_TO_APPROVE, self::OFFERS_TO_RELEASE, self::REVISIONS_TO_RELEASE,
        self::INCENTIVES_TO_APPROVE, self::INCENTIVES_TO_PAY, self::REFERRALS_TO_REVIEW,
        self::FEEDBACK_TO_GIVE, self::JOINING_DETAILS_TO_VERIFY,
    ];

    public function __construct(
        private readonly HierarchyService $hierarchy,
        private readonly SalaryApprovals $salaryApprovals,
    ) {}

    /**
     * Critical items first, then attention items, each group keeping its declared order.
     *
     * @return Collection<int, array{key: string, label: string, priority: string, count: int, url: string|null}>
     */
    public function pendingWork(?User $user = null): Collection
    {
        $visibleIds = $user !== null ? $this->hierarchy->visibleEmployeeIdsFor($user) : null;

        $items = collect([
            ...($user !== null ? $this->decisionsFor($user, $visibleIds) : []),
            $this->overdueRecruiterActions($visibleIds),
            $this->overdueFollowups($visibleIds),
            $this->interviewsMissingFeedback($visibleIds, $user),
            $this->unconfirmedInterviews($visibleIds),
            $this->selectedWithoutOffer($visibleIds),
            $this->offersExpiringSoon($visibleIds),
            $this->joiningDatePassedNotJoined($visibleIds),
            $this->handoversSentBack($visibleIds),
            $this->requisitionsPastClosingDate($user),
            $this->acceptedWithoutJoiningConfirmation($visibleIds),
            $this->offerAcceptancePending($visibleIds),
            $this->followupsDueToday($visibleIds),
            $this->ageingRequisitions($user),
            $this->stalledCandidates($visibleIds),
        ]);

        return $items
            ->filter(fn (array $item) => $item['count'] > 0)
            ->sortBy(fn (array $item) => $item['priority'] === 'critical' ? 0 : 1)
            ->values();
    }

    /**
     * @return Collection<int, array{key: string, label: string, severity: string, message: string}>
     */
    public function alerts(?User $user = null): Collection
    {
        $visibleIds = $user !== null ? $this->hierarchy->visibleEmployeeIdsFor($user) : null;
        $alerts = collect();

        // Phase 8.5 (DF-14): two consecutive seven-day windows of whole business-timezone days —
        // the last seven days including today, and the seven before — with no gap between them.
        $thisWeek = MetricPeriod::lastDays(7);
        $lastWeek = $thisWeek->previous();
        $thisWeek = app(RecruitmentAnalyticsService::class)->turnUpAnalysis($thisWeek->from, $thisWeek->lastInstant(), $user);
        $lastWeek = app(RecruitmentAnalyticsService::class)->turnUpAnalysis($lastWeek->from, $lastWeek->lastInstant(), $user);

        if ($thisWeek['turnup_percent'] !== null && $lastWeek['turnup_percent'] !== null
            && $thisWeek['turnup_percent'] < $lastWeek['turnup_percent'] - 5) {
            $alerts->push([
                'key' => 'turnup_drop',
                'label' => 'Turn-up ratio dropped',
                'severity' => 'warning',
                'message' => "Turn-up ratio dropped from {$lastWeek['turnup_percent']}% to {$thisWeek['turnup_percent']}% this week.",
            ]);
        }

        $positionsAtRisk = app(RecruitmentAnalyticsService::class)->positionHealth($user)
            ->whereIn('risk', ['critical', 'at_risk']);

        if ($positionsAtRisk->isNotEmpty()) {
            $alerts->push([
                'key' => 'positions_at_risk',
                'label' => 'Positions at risk',
                'severity' => $positionsAtRisk->contains('risk', 'critical') ? 'critical' : 'warning',
                'message' => trans_choice('{1} 1 position needs attention: too few candidates or open too long.|[2,*] :count positions need attention: too few candidates or open too long.', $positionsAtRisk->count()),
            ]);
        }

        $offersAwaiting = Offer::query()
            ->where('status', OfferStatus::Released)
            ->when($visibleIds !== null, fn (Builder $q) => $q->whereHas('candidateApplication', fn (Builder $a) => $a->whereIn('recruiter_id', $visibleIds)))
            ->count();

        if ($offersAwaiting > 0) {
            $alerts->push([
                'key' => 'offers_awaiting_acceptance',
                'label' => 'Offers awaiting acceptance',
                'severity' => 'warning',
                'message' => "{$offersAwaiting} offer(s) awaiting candidate acceptance.",
            ]);
        }

        $joiningRisks = app(RecruitmentAnalyticsService::class)->joiningRisks($user);
        $approaching = $joiningRisks->where('risk', 'yellow')->count();

        if ($approaching > 0) {
            $alerts->push([
                'key' => 'joining_dates_approaching',
                'label' => 'Joining dates approaching',
                'severity' => 'warning',
                'message' => "{$approaching} joining date(s) are approaching without confirmation.",
            ]);
        }

        return $alerts;
    }

    /**
     * The salaries that wait for this person's approval. An approver need not have any other work here.
     *
     * @return array{key: string, label: string, priority: string, count: int, url: string|null}
     */
    private function salariesToApprove(User $user): array
    {
        $count = count($this->salaryApprovals->waitingFor($user));

        return [
            'key' => self::SALARIES_TO_APPROVE,
            'label' => 'Salaries to approve',
            'priority' => 'critical',
            'count' => $count,
            'url' => $count > 0 ? SalaryApprovalResource::getUrl('index') : null,
        ];
    }

    /**
     * What only this person, or someone with the same authority, can decide: shown to nobody who may not.
     *
     * @param  Collection<int, int>|null  $visibleIds
     * @return list<array{key: string, label: string, priority: string, count: int, url: string|null}>
     */
    private function decisionsFor(User $user, ?Collection $visibleIds): array
    {
        $decision = fn (string $key, string $label, Builder $query, string $url): array => ['key' => $key, 'label' => $label, 'priority' => 'critical', 'count' => $query->count(), 'url' => $url];
        $ofVisibleRecruiter = fn (Builder $application) => $application->when($visibleIds !== null, fn (Builder $q) => $q->whereIn('recruiter_id', $visibleIds));
        $incentives = fn (IncentiveCalculationStatus $status): Builder => RecruiterIncentiveCalculation::query()
            ->where('status', $status)
            ->when($visibleIds !== null, fn (Builder $q) => $q->whereIn('employee_id', $visibleIds))
            ->when($user->employee_id !== null, fn (Builder $q) => $q->where('employee_id', '!=', $user->employee_id));
        $withStatus = fn (string $status): array => ['filters' => ['status' => ['value' => $status]]];
        $items = [];

        if ($user->employee_id !== null) {
            $items[] = $decision(
                self::FEEDBACK_TO_GIVE,
                'Interviews waiting for your feedback',
                Interview::query()->withExistingCandidate()->awaitingFeedback()->where('interviewer_id', $user->employee_id),
                $this->awaitingFeedbackUrl(),
            );
        }

        if ($user->can('requisitions.approve')) {
            $items[] = $decision(
                self::REQUISITIONS_TO_APPROVE,
                'Requisitions to approve',
                RecruitmentRequisition::query()->visibleTo($user)->where('status', RequisitionStatus::PendingApproval)
                    ->where(fn (Builder $q) => $q->whereNull('created_by')->orWhere('created_by', '!=', $user->employee_id ?? 0)),
                RecruitmentRequisitionResource::getUrl('index', $withStatus(RequisitionStatus::PendingApproval->value)),
            );
        }

        $items[] = $this->salariesToApprove($user);
        $salariesAreApproved = $this->salaryApprovals->areNeeded();

        // With an approved salary, whoever manages the offer sends it out.
        if ($user->can('offers.release') || ($salariesAreApproved && $user->can('offers.manage'))) {
            $items[] = $decision(
                self::OFFERS_TO_RELEASE,
                'Offers to release',
                $this->salaryApprovals->readyToRelease(Offer::query())->whereHas('candidateApplication', $ofVisibleRecruiter),
                OfferResource::getUrl('index', $salariesAreApproved ? ['filters' => ['ready_to_release' => ['isActive' => true]]] : $withStatus(OfferStatus::Initiated->value)),
            );
            $items[] = $decision(
                self::REVISIONS_TO_RELEASE,
                'Revised offers to release',
                Offer::query()->where('status', OfferStatus::Released)
                    ->whereHas('revisions', fn (Builder $revision) => $revision->where('status', OfferRevisionStatus::Pending))
                    ->whereHas('candidateApplication', $ofVisibleRecruiter),
                OfferResource::getUrl('index', $withStatus(OfferStatus::Released->value)),
            );
        }

        if ($user->can('incentives.approve')) {
            $items[] = $decision(self::INCENTIVES_TO_APPROVE, 'Incentives to approve', $incentives(IncentiveCalculationStatus::PendingVerification), RecruiterIncentiveCalculationResource::getUrl('index', $withStatus(IncentiveCalculationStatus::PendingVerification->value)));
        }

        if ($user->can('incentives.pay')) {
            $items[] = $decision(self::INCENTIVES_TO_PAY, 'Incentives to pay', $incentives(IncentiveCalculationStatus::Payable), RecruiterIncentiveCalculationResource::getUrl('index', $withStatus(IncentiveCalculationStatus::Payable->value)));
        }

        if ($user->can('referrals.review')) {
            $items[] = $decision(
                self::REFERRALS_TO_REVIEW,
                'Referrals to review',
                EmployeeReferral::query()->visibleTo($user)->whereIn('status', [ReferralStatus::Submitted, ReferralStatus::UnderReview]),
                EmployeeReferralResource::getUrl('index', ['filters' => ['pending_review' => ['isActive' => true]]]),
            );
        }

        // Of their own candidates: the check is the recruiter's, not everybody's above them.
        if ($user->can('joining.confirm') && $user->employee_id !== null) {
            $items[] = $decision(
                self::JOINING_DETAILS_TO_VERIFY,
                'Joining details to verify',
                CandidateJoining::query()->whereDocumentation(DocumentationStatus::ToVerify)->whereHas('candidateApplication', fn (Builder $application) => $application->where('recruiter_id', $user->employee_id)),
                CandidateJoiningResource::getUrl('index', ['filters' => ['documentation' => ['value' => DocumentationStatus::ToVerify->value]]]),
            );
        }

        return $items;
    }

    /**
     * Phase 6: overdue Action Center items (automation, escalation or manager-assigned) — counted
     * here so the dashboard queue links into the Action Center rather than duplicating it.
     *
     * @param  Collection<int, int>|null  $visibleIds
     * @return array{key: string, label: string, priority: string, count: int, url: string|null}
     */
    private function overdueRecruiterActions(?Collection $visibleIds): array
    {
        $count = RecruiterAction::query()
            ->open()
            ->where('due_at', '<', now())
            ->when($visibleIds !== null, fn (Builder $q) => $q->whereIn('owner_id', $visibleIds))
            ->count();

        return [
            'key' => 'overdue_actions',
            'label' => 'Action Center items overdue',
            'priority' => 'critical',
            'count' => $count,
            'url' => RecruiterActionResource::getUrl('index', ['tab' => 'overdue']),
        ];
    }

    /**
     * @param  Collection<int, int>|null  $visibleIds
     * @return array{key: string, label: string, priority: string, count: int, url: string|null}
     */
    private function overdueFollowups(?Collection $visibleIds): array
    {
        $count = RecruitmentFollowup::query()
            ->where('status', FollowupStatus::Pending)
            ->where('followup_date', '<', now())
            ->when($visibleIds !== null, fn (Builder $q) => $q->whereIn('recruiter_id', $visibleIds))
            ->count();

        return [
            'key' => 'overdue_followups',
            'label' => 'Follow-ups overdue',
            'priority' => 'critical',
            'count' => $count,
            'url' => RecruitmentFollowupResource::getUrl('index', ['filters' => ['overdue' => ['value' => true]]]),
        ];
    }

    /**
     * Other people's feedback the candidates wait for; a person's own is among their decisions.
     *
     * @param  Collection<int, int>|null  $visibleIds
     * @return array{key: string, label: string, priority: string, count: int, url: string|null}
     */
    private function interviewsMissingFeedback(?Collection $visibleIds, ?User $user): array
    {
        $count = Interview::query()
            ->withExistingCandidate()
            ->awaitingFeedback()
            ->when($user?->employee_id !== null, fn (Builder $q) => $q->where('interviewer_id', '!=', $user->employee_id))
            ->when($visibleIds !== null, fn (Builder $q) => $q->whereHas('candidateApplication', fn (Builder $a) => $a->whereIn('recruiter_id', $visibleIds)))
            ->count();

        return [
            'key' => 'interview_feedback_pending',
            'label' => 'Interview feedback pending',
            'priority' => 'critical',
            'count' => $count,
            'url' => $this->awaitingFeedbackUrl(),
        ];
    }

    private function awaitingFeedbackUrl(): string
    {
        return InterviewResource::getUrl('index', ['filters' => ['awaiting_feedback' => ['isActive' => true], 'rounds' => ['value' => InterviewsTable::ALL_ROUNDS]]]);
    }

    /**
     * Upcoming Scheduled/Rescheduled interviews (not yet Confirmed) starting within the next
     * UNCONFIRMED_INTERVIEW_WINDOW_DAYS days — the candidate may not turn up if nobody confirms.
     *
     * @param  Collection<int, int>|null  $visibleIds
     * @return array{key: string, label: string, priority: string, count: int, url: string|null}
     */
    private function unconfirmedInterviews(?Collection $visibleIds): array
    {
        $count = Interview::query()
            ->whereIn('status', InterviewStatus::unconfirmed())
            ->whereBetween('scheduled_at', [now(), now()->addDays(self::UNCONFIRMED_INTERVIEW_WINDOW_DAYS)])
            ->when($visibleIds !== null, fn (Builder $q) => $q->whereHas('candidateApplication', fn (Builder $a) => $a->whereIn('recruiter_id', $visibleIds)))
            ->count();

        return [
            'key' => 'unconfirmed_interviews',
            'label' => 'Upcoming interviews not yet confirmed',
            'priority' => 'critical',
            'count' => $count,
            'url' => InterviewResource::getUrl('index', ['filters' => ['status' => ['value' => InterviewStatus::Scheduled->value], 'rounds' => ['value' => InterviewsTable::ALL_ROUNDS]]]),
        ];
    }

    /**
     * @param  Collection<int, int>|null  $visibleIds
     * @return array{key: string, label: string, priority: string, count: int, url: string|null}
     */
    private function selectedWithoutOffer(?Collection $visibleIds): array
    {
        $count = CandidateApplication::query()
            ->where('current_stage', 'selected')
            ->where('status', ApplicationStatus::Active)
            ->whereDoesntHave('offers')
            ->when($visibleIds !== null, fn (Builder $q) => $q->whereIn('recruiter_id', $visibleIds))
            ->count();

        return [
            'key' => 'selected_without_offer',
            'label' => 'Selected candidates without an offer',
            'priority' => 'critical',
            'count' => $count,
            'url' => CandidateApplicationResource::getUrl('index', ['filters' => ['current_stage' => ['value' => 'selected']]]),
        ];
    }

    /**
     * Released offers whose validity (offer_expiry) ends within `offer_expiry_alert_days`.
     *
     * @param  Collection<int, int>|null  $visibleIds
     * @return array{key: string, label: string, priority: string, count: int, url: string|null}
     */
    private function offersExpiringSoon(?Collection $visibleIds): array
    {
        $alertDays = (int) RecruitmentSetting::get('offer_expiry_alert_days', 3);

        $count = Offer::query()
            ->where('status', OfferStatus::Released)
            ->whereNotNull('offer_expiry')
            ->whereBetween('offer_expiry', [MetricPeriod::now()->toDateString(), MetricPeriod::now()->addDays($alertDays)->toDateString()])
            ->when($visibleIds !== null, fn (Builder $q) => $q->whereHas('candidateApplication', fn (Builder $a) => $a->whereIn('recruiter_id', $visibleIds)))
            ->count();

        return [
            'key' => 'offers_expiring',
            'label' => "Offers expiring within {$alertDays} days",
            'priority' => 'critical',
            'count' => $count,
            'url' => OfferResource::getUrl('index', ['filters' => ['status' => ['value' => OfferStatus::Released->value]]]),
        ];
    }

    /**
     * @param  Collection<int, int>|null  $visibleIds
     * @return array{key: string, label: string, priority: string, count: int, url: string|null}
     */
    private function acceptedWithoutJoiningConfirmation(?Collection $visibleIds): array
    {
        $count = Offer::query()
            ->where('status', OfferStatus::Accepted)
            ->whereDoesntHave('joining', fn (Builder $q) => $q->where('status', '!=', JoiningStatus::Expected->value))
            ->when($visibleIds !== null, fn (Builder $q) => $q->whereHas('candidateApplication', fn (Builder $a) => $a->whereIn('recruiter_id', $visibleIds)))
            ->count();

        return [
            'key' => 'joining_confirmation_pending',
            'label' => 'Selected candidates requiring joining confirmation',
            'priority' => 'attention',
            'count' => $count,
            'url' => CandidateJoiningResource::getUrl('index', ['filters' => ['status' => ['value' => JoiningStatus::Expected->value]]]),
        ];
    }

    /**
     * The joinings list has no "date passed" filter option yet, so the link filters to Expected
     * (the most common overdue status); the list's default expected_doj ascending sort then puts
     * the oldest overdue joiners first.
     *
     * @param  Collection<int, int>|null  $visibleIds
     * @return array{key: string, label: string, priority: string, count: int, url: string|null}
     */
    private function joiningDatePassedNotJoined(?Collection $visibleIds): array
    {
        $count = CandidateJoining::query()
            ->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed])
            ->whereDate('expected_doj', '<', MetricPeriod::now()->toDateString())
            ->when($visibleIds !== null, fn (Builder $q) => $q->whereHas('candidateApplication', fn (Builder $a) => $a->whereIn('recruiter_id', $visibleIds)))
            ->count();

        return [
            'key' => 'joining_date_passed',
            'label' => 'Joining date passed, not yet joined',
            'priority' => 'critical',
            'count' => $count,
            'url' => CandidateJoiningResource::getUrl('index', ['filters' => ['status' => ['value' => JoiningStatus::Expected->value]]]),
        ];
    }

    /**
     * Hand-overs HumIQ did not take, or whose documents it asked for again: the person is not expected there until the
     * hand-over is sent once more.
     *
     * @param  Collection<int, int>|null  $visibleIds
     * @return array{key: string, label: string, priority: string, count: int, url: string|null}
     */
    private function handoversSentBack(?Collection $visibleIds): array
    {
        return [
            'key' => 'humiq_sent_back',
            'label' => 'Hand-overs HumIQ sent back for correction',
            'priority' => 'critical',
            'count' => app(HumiqCorrections::class)->applicationsSentBack($visibleIds)->count(),
            'url' => CandidateJoiningResource::getUrl('index', ['filters' => ['humiq_sent_back' => ['isActive' => true]]]),
        ];
    }

    /**
     * @param  Collection<int, int>|null  $visibleIds
     * @return array{key: string, label: string, priority: string, count: int, url: string|null}
     */
    private function offerAcceptancePending(?Collection $visibleIds): array
    {
        $count = Offer::query()
            ->where('status', OfferStatus::Released)
            ->when($visibleIds !== null, fn (Builder $q) => $q->whereHas('candidateApplication', fn (Builder $a) => $a->whereIn('recruiter_id', $visibleIds)))
            ->count();

        return [
            'key' => 'offer_acceptance_pending',
            'label' => 'Offer acceptance pending',
            'priority' => 'attention',
            'count' => $count,
            'url' => OfferResource::getUrl('index', ['filters' => ['status' => ['value' => OfferStatus::Released->value]]]),
        ];
    }

    /**
     * @param  Collection<int, int>|null  $visibleIds
     * @return array{key: string, label: string, priority: string, count: int, url: string|null}
     */
    private function followupsDueToday(?Collection $visibleIds): array
    {
        $count = RecruitmentFollowup::query()
            ->where('status', FollowupStatus::Pending)
            ->whereBetween('followup_date', [now(), MetricPeriod::now()->endOfDay()])
            ->when($visibleIds !== null, fn (Builder $q) => $q->whereIn('recruiter_id', $visibleIds))
            ->count();

        return [
            'key' => 'followups_due_today',
            'label' => 'Candidates requiring follow-up today',
            'priority' => 'attention',
            'count' => $count,
            'url' => RecruitmentFollowupResource::getUrl('index', ['filters' => ['status' => ['value' => FollowupStatus::Pending->value]]]),
        ];
    }

    /**
     * Open requisitions whose planned closing date has gone by: extend the date, put them on hold or
     * close them.
     *
     * @return array{key: string, label: string, priority: string, count: int, url: string|null}
     */
    private function requisitionsPastClosingDate(?User $user): array
    {
        $count = RecruitmentRequisition::query()
            ->when($user !== null, fn (Builder $q) => $q->visibleTo($user))
            ->pastClosingDate()
            ->count();

        return [
            'key' => 'requisitions_past_closing_date',
            'label' => 'Open requisitions past their closing date',
            'priority' => 'critical',
            'count' => $count,
            'url' => RecruitmentRequisitionResource::getUrl('index', ['filters' => ['past_closing_date' => ['isActive' => true]]]),
        ];
    }

    /**
     * Open requisitions past `vacancy_ageing_alert_days` — reuses RecruitmentAnalyticsService's
     * vacancyAgeing() (and its multi-column requisition hierarchy scope) rather than re-deriving
     * ageing here.
     *
     * @return array{key: string, label: string, priority: string, count: int, url: string|null}
     */
    private function ageingRequisitions(?User $user): array
    {
        $count = app(RecruitmentAnalyticsService::class)->vacancyAgeing($user)
            ->filter(fn (array $row) => $row['is_overdue'] && $row['requisition']->status === RequisitionStatus::Open)
            ->count();

        return [
            'key' => 'ageing_requisitions',
            'label' => 'Open requisitions past the ageing threshold',
            'priority' => 'attention',
            'count' => $count,
            'url' => RecruitmentRequisitionResource::getUrl('index', ['filters' => ['status' => ['value' => RequisitionStatus::Open->value]]]),
        ];
    }

    /**
     * Active, not-yet-joined applications with no stage change (candidate_stage_histories row) for
     * `candidate_stall_days`. Applications younger than the window are never "stalled".
     *
     * @param  Collection<int, int>|null  $visibleIds
     * @return array{key: string, label: string, priority: string, count: int, url: string|null}
     */
    private function stalledCandidates(?Collection $visibleIds): array
    {
        $stallDays = (int) RecruitmentSetting::get('candidate_stall_days', 7);
        $threshold = now()->subDays($stallDays);

        $count = CandidateApplication::query()
            ->where('status', ApplicationStatus::Active)
            ->where('current_stage', '!=', CandidateStage::Joined)
            ->where('created_at', '<', $threshold)
            // Phase 8.5 (DF-9): only a genuine stage move counts as movement — a hold or reactivation
            // does not un-stall an application.
            ->whereDoesntHave('stageHistory', fn (Builder $q) => $q->pipelineStageEntries()->where('candidate_stage_histories.created_at', '>=', $threshold))
            ->when($visibleIds !== null, fn (Builder $q) => $q->whereIn('recruiter_id', $visibleIds))
            ->count();

        return [
            'key' => 'stalled_candidates',
            'label' => "Candidates with no stage movement for {$stallDays}+ days",
            'priority' => 'attention',
            'count' => $count,
            'url' => CandidateApplicationResource::getUrl('index', ['filters' => ['status' => ['value' => ApplicationStatus::Active->value]]]),
        ];
    }
}
