<?php

namespace App\Filament\Widgets;

use App\Enums\CandidateStage;
use App\Enums\JoiningStatus;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Widgets\Concerns\AuthorizesWidget;
use App\Models\CandidateJoining;
use App\Models\RecruitmentDailyActivity;
use App\Models\RecruitmentFollowup;
use App\Models\User;
use App\Services\HierarchyService;
use App\Services\Metrics\MetricPeriod;
use App\Services\RecruitmentAnalyticsService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\On;

/**
 * The Joining Tracker executive control center (Stage 4, Module 4) — summary cards, a Selected ->
 * ... -> Joined pipeline, a green/amber/red risk panel, and a "Joining Tomorrow" action panel.
 * Every number reuses an existing method: RecruitmentAnalyticsService::joiningAnalytics()/funnel()
 * and CandidateJoining::riskLevel() (unfiltered here, unlike joiningRisks() which drops green) —
 * this widget only assembles and presents, it computes nothing new.
 *
 * Phase 8.5 (DF-10): the summary and the pipeline show the same "Joined" — hires this month
 * (hiring.hires: joining records marked Joined, by actual joining date) — and the pipeline shows
 * this month's genuine stage entries (pipeline.stage_activity), in business-timezone days.
 */
class JoiningControlCenterWidget extends Widget
{
    use AuthorizesWidget;

    protected static function requiredPermission(): string
    {
        return 'joining.confirm';
    }

    /**
     * Rows shown per risk group; the group header always shows the full count and a "view all" link
     * when truncated.
     */
    public const int RISK_GROUP_LIMIT = 5;

    protected static bool $isLazy = false;

    protected string $view = 'filament.widgets.joining-control-center';

    protected int|string|array $columnSpan = 'full';

    /**
     * @var Collection<int, CandidateJoining>|null
     */
    private ?Collection $activeJoiningsCache = null;

    /**
     * A contact saved from a row (App\Livewire\CandidateContact) changes "Last contact".
     */
    #[On('refresh-page')]
    public function refreshAfterContact(): void {}

    /**
     * @return array{today: int, tomorrow: int, this_week: int, confirmed: int, needs_followup: int, high_risk: int, no_show: int, joined: int}
     */
    public function getSummary(): array
    {
        /** @var User $user */
        $user = Filament::auth()->user();
        $month = MetricPeriod::preset('this_month');
        $analytics = app(RecruitmentAnalyticsService::class)->joiningAnalytics($month->from, $month->lastInstant(), $user);

        $active = $this->activeJoinings();
        $byRisk = $active->groupBy(fn (CandidateJoining $j) => $j->riskLevel());

        return [
            'today' => $analytics['today'],
            'tomorrow' => $analytics['tomorrow'],
            'this_week' => $analytics['next_7_days'],
            'confirmed' => $active->where('status', JoiningStatus::Confirmed)->count(),
            'needs_followup' => $byRisk->get('yellow', collect())->count(),
            'high_risk' => $byRisk->get('red', collect())->count(),
            'no_show' => $analytics['no_show'],
            'joined' => $analytics['joined'],
        ];
    }

    /**
     * @return array<int, array{label: string, count: int}>
     */
    public function getPipeline(): array
    {
        /** @var User $user */
        $user = Filament::auth()->user();
        $analytics = app(RecruitmentAnalyticsService::class);
        $month = MetricPeriod::preset('this_month');
        $funnel = $analytics->stageActivity($month->from, $month->lastInstant(), $user)->keyBy(fn (array $row) => $row['stage']->value);
        $joiningAnalytics = $analytics->joiningAnalytics($month->from, $month->lastInstant(), $user);

        return [
            ['label' => 'Selected', 'count' => $funnel->get(CandidateStage::Selected->value)['count'] ?? 0],
            ['label' => 'Offer Released', 'count' => $funnel->get(CandidateStage::OfferReleased->value)['count'] ?? 0],
            ['label' => 'Offer Accepted', 'count' => $funnel->get(CandidateStage::OfferAccepted->value)['count'] ?? 0],
            ['label' => 'Joining Confirmed', 'count' => $funnel->get(CandidateStage::JoiningConfirmed->value)['count'] ?? 0],
            ['label' => 'Joining Today', 'count' => $joiningAnalytics['today']],
            ['label' => 'Joined', 'count' => $funnel->get(CandidateStage::Joined->value)['count'] ?? 0],
        ];
    }

    /**
     * The first RISK_GROUP_LIMIT joinings per risk level, soonest DOJ first — see getRiskGroupTotals()
     * for the untruncated counts.
     *
     * @return array{green: Collection<int, CandidateJoining>, yellow: Collection<int, CandidateJoining>, red: Collection<int, CandidateJoining>}
     */
    public function getRiskGroups(): array
    {
        $byRisk = $this->activeJoinings()->groupBy(fn (CandidateJoining $j) => $j->riskLevel());

        return [
            'green' => $byRisk->get('green', collect())->take(self::RISK_GROUP_LIMIT)->values(),
            'yellow' => $byRisk->get('yellow', collect())->take(self::RISK_GROUP_LIMIT)->values(),
            'red' => $byRisk->get('red', collect())->take(self::RISK_GROUP_LIMIT)->values(),
        ];
    }

    /**
     * @return array{green: int, yellow: int, red: int}
     */
    public function getRiskGroupTotals(): array
    {
        $byRisk = $this->activeJoinings()->countBy(fn (CandidateJoining $j) => $j->riskLevel());

        return [
            'green' => $byRisk->get('green', 0),
            'yellow' => $byRisk->get('yellow', 0),
            'red' => $byRisk->get('red', 0),
        ];
    }

    /**
     * @return Collection<int, array{joining: CandidateJoining, lastContact: Carbon|null}>
     */
    public function getTomorrowJoinings(): Collection
    {
        /** @var User $user */
        $user = Filament::auth()->user();
        $visibleIds = app(HierarchyService::class)->visibleEmployeeIdsFor($user);

        $joinings = CandidateJoining::query()
            ->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed])
            ->whereDate('expected_doj', MetricPeriod::now()->addDay()->toDateString())
            ->when($visibleIds !== null, fn (Builder $q) => $q->whereHas('candidateApplication', fn (Builder $a) => $a->whereIn('recruiter_id', $visibleIds)))
            ->with(['candidateApplication.candidate', 'candidateApplication.requisition.designation', 'candidateApplication.recruiter'])
            ->get();

        if ($joinings->isEmpty()) {
            return collect();
        }

        $applicationIds = $joinings->pluck('candidateApplication.id');

        $lastActivity = RecruitmentDailyActivity::query()
            ->whereIn('candidate_application_id', $applicationIds)
            ->orderByDesc('activity_datetime')
            ->get(['candidate_application_id', 'activity_datetime'])
            ->unique('candidate_application_id')
            ->keyBy('candidate_application_id');

        $lastFollowup = RecruitmentFollowup::query()
            ->whereIn('candidate_application_id', $applicationIds)
            ->orderByDesc('followup_date')
            ->get(['candidate_application_id', 'followup_date'])
            ->unique('candidate_application_id')
            ->keyBy('candidate_application_id');

        return $joinings->map(function (CandidateJoining $joining) use ($lastActivity, $lastFollowup) {
            $appId = $joining->candidateApplication->id;
            $activityAt = $lastActivity->get($appId)?->activity_datetime;
            $followupAt = $lastFollowup->get($appId)?->followup_date;
            $lastContact = collect([$activityAt, $followupAt])->filter()->sortDesc()->first();

            return ['joining' => $joining, 'lastContact' => $lastContact];
        });
    }

    public function candidateUrl(CandidateJoining $joining): string
    {
        return CandidateApplicationResource::getUrl('view', ['record' => $joining->candidateApplication]);
    }

    public function joiningsIndexUrl(): string
    {
        return CandidateJoiningResource::getUrl('index');
    }

    /**
     * Signed day count from today to the expected DOJ (negative once overdue).
     */
    public function daysToDoj(CandidateJoining $joining): int
    {
        return (int) MetricPeriod::now()->startOfDay()->diffInDays(CarbonImmutable::parse($joining->expected_doj->toDateString(), MetricPeriod::timezone()), false);
    }

    public function daysToDojLabel(CandidateJoining $joining): string
    {
        $days = $this->daysToDoj($joining);

        return match (true) {
            $days === 0 => 'Joining today',
            $days === 1 => 'In 1 day',
            $days > 1 => "In {$days} days",
            $days === -1 => '1 day overdue',
            default => abs($days).' days overdue',
        };
    }

    public function isConfirmed(CandidateJoining $joining): bool
    {
        return $joining->status === JoiningStatus::Confirmed;
    }

    /**
     * Active (Expected/Confirmed) joinings in the viewer's hierarchy, soonest DOJ first. Memoized for
     * the render so the summary, risk groups, and totals share one query.
     *
     * @return Collection<int, CandidateJoining>
     */
    private function activeJoinings(): Collection
    {
        if ($this->activeJoiningsCache !== null) {
            return $this->activeJoiningsCache;
        }

        /** @var User $user */
        $user = Filament::auth()->user();
        $visibleIds = app(HierarchyService::class)->visibleEmployeeIdsFor($user);

        return $this->activeJoiningsCache = CandidateJoining::query()
            ->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed])
            ->when($visibleIds !== null, fn (Builder $q) => $q->whereHas('candidateApplication', fn (Builder $a) => $a->whereIn('recruiter_id', $visibleIds)))
            ->with(['candidateApplication.candidate', 'candidateApplication.requisition.designation'])
            ->orderBy('expected_doj')
            ->get();
    }
}
