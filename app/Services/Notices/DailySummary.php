<?php

namespace App\Services\Notices;

use App\Enums\ActionPriority;
use App\Enums\CandidateStage;
use App\Enums\InterviewStatus;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Interviews\InterviewResource;
use App\Filament\Resources\SalaryApprovals\SalaryApprovalResource;
use App\Models\CandidateJoining;
use App\Models\CandidateStageHistory;
use App\Models\Interview;
use App\Models\OfferStatusHistory;
use App\Models\User;
use App\Services\HierarchyService;
use App\Services\Metrics\MetricPeriod;
use App\Services\NotificationDispatchService;
use App\Services\RecruitmentActionCenterService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * One notice each working morning instead of a reminder for every open item: what waits for the person's decision, what
 * is planned today, what is late and, for whoever leads a team, what happened since the last working day. Recruiters
 * read of their own work, managers of their team's, HR leaders of everybody's. It names nobody, and somebody for whom
 * there is nothing to say gets none.
 */
class DailySummary
{
    /**
     * The hours, in the client's time zone, in which it may be sent. An hourly run that was missed is made up for by the
     * next one, while a person whose morning was empty is not written to in the afternoon.
     */
    public const int FROM_HOUR = 9;

    public const int UNTIL_HOUR = 12;

    private const int MOST_LATE_ITEMS = 5;

    /**
     * Counted elsewhere in the summary, or waiting for somebody outside the team.
     *
     * @var list<string>
     */
    private const array NOT_LATE = ['followups_due_today', 'offer_acceptance_pending', 'joining_confirmation_pending'];

    public function __construct(
        private readonly StaffAudience $audience,
        private readonly NotificationDispatchService $notifications,
        private readonly RecruitmentActionCenterService $actionCenter,
        private readonly HierarchyService $hierarchy,
    ) {}

    /**
     * @return int how many people were written to
     */
    public function send(): int
    {
        $now = MetricPeriod::now();

        if ($now->isWeekend() || $now->hour < self::FROM_HOUR || $now->hour >= self::UNTIL_HOUR) {
            return 0;
        }

        $key = 'daily-summary-'.$now->toDateString();

        return $this->audience->everyone()
            ->reject(fn (User $user): bool => $this->notifications->alreadySent($user, $key))
            ->filter(fn (User $user): bool => $this->write($user, $now, $key))
            ->count();
    }

    private function write(User $user, CarbonImmutable $now, string $key): bool
    {
        $seesCandidates = $user->can('candidates.viewAny');
        $visibleIds = $this->hierarchy->visibleEmployeeIdsFor($user);
        // Without candidates of their own, people read of what only they can do: the feedback they owe, the salaries they approve.
        $pending = $this->actionCenter->pendingWork($user)
            ->when(! $seesCandidates, fn (Collection $items): Collection => $items->whereIn('key', [RecruitmentActionCenterService::FEEDBACK_TO_GIVE, RecruitmentActionCenterService::SALARIES_TO_APPROVE]));
        $decisions = $pending->whereIn('key', RecruitmentActionCenterService::DECISIONS);
        $late = $pending->whereNotIn('key', [...RecruitmentActionCenterService::DECISIONS, ...self::NOT_LATE]);

        $parts = array_filter([
            $this->sentence('Waiting for you', $this->counts($decisions)),
            $this->sentence('Today', $this->today($user, $visibleIds, $now, (int) ($pending->firstWhere('key', 'followups_due_today')['count'] ?? 0))),
            $this->sentence('Late or at risk', $this->lateItems($late)),
            $seesCandidates && ($visibleIds === null || $visibleIds->count() > 1) ? $this->sinceLastWorkingDay($visibleIds, $now) : null,
        ]);

        if ($parts === []) {
            return false;
        }

        $this->notifications->alert(
            $user,
            'Daily summary',
            'Your summary for '.$now->format('l, d M'),
            implode(' ', $parts),
            'info',
            match (true) {
                $seesCandidates => Dashboard::getUrl(),
                $decisions->contains('key', RecruitmentActionCenterService::SALARIES_TO_APPROVE) => SalaryApprovalResource::getUrl(),
                $user->can('viewAny', Interview::class) => InterviewResource::getUrl(),
                default => null,
            },
            $key,
            $decisions->isNotEmpty() ? ActionPriority::High : ActionPriority::Low,
        );

        return true;
    }

    /**
     * @param  Collection<int, int>|null  $visibleIds
     * @return list<string>
     */
    private function today(User $user, ?Collection $visibleIds, CarbonImmutable $now, int $followups): array
    {
        $interviews = Interview::query()
            ->whereIn('status', [...InterviewStatus::unconfirmed(), InterviewStatus::Confirmed])
            ->whereDate('scheduled_at', $now->toDateString())
            ->when($visibleIds !== null, fn (Builder $query) => $query->where(fn (Builder $either) => $either
                ->whereIn('interviewer_id', $visibleIds)
                ->orWhereHas('candidateApplication', fn (Builder $application) => $application->whereIn('recruiter_id', $visibleIds))))
            ->count();

        $joinings = ! $user->can('candidates.viewAny') ? 0 : CandidateJoining::query()
            ->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed])
            ->whereDate('expected_doj', $now->toDateString())
            ->when($visibleIds !== null, fn (Builder $query) => $query->whereHas('candidateApplication', fn (Builder $application) => $application->whereIn('recruiter_id', $visibleIds)))
            ->count();

        return $this->worded(['interview' => $interviews, 'joining' => $joinings, 'follow-up' => $followups]);
    }

    /**
     * @param  Collection<int, int>|null  $visibleIds
     */
    private function sinceLastWorkingDay(?Collection $visibleIds, CarbonImmutable $now): ?string
    {
        $today = $now->startOfDay();
        $from = $today->previousWeekday();
        $instants = [$from->utc(), $today->utc()->subSecond()];
        $ofTeam = fn (Builder $application) => $application->when($visibleIds !== null, fn (Builder $query) => $query->whereIn('recruiter_id', $visibleIds));

        $offers = fn (OfferStatus $status): int => OfferStatusHistory::query()
            ->where('to_status', $status)
            ->whereBetween('created_at', $instants)
            ->whereHas('offer.candidateApplication', $ofTeam)
            ->count();

        $news = [
            'candidate selected' => CandidateStageHistory::query()->milestoneEntries()
                ->where('new_stage', CandidateStage::Selected)
                ->whereBetween('candidate_stage_histories.created_at', $instants)
                ->whereHas('candidateApplication', $ofTeam)
                ->distinct()
                ->count('candidate_application_id'),
            'offer accepted' => $offers(OfferStatus::Accepted),
            'offer declined' => $offers(OfferStatus::Rejected),
            'candidate joined' => CandidateJoining::query()
                ->where('status', JoiningStatus::Joined)
                ->whereDate('actual_doj', '>=', $from->toDateString())
                ->whereDate('actual_doj', '<', $today->toDateString())
                ->whereHas('candidateApplication', $ofTeam)
                ->count(),
        ];

        return $this->sentence(
            $from->equalTo($today->subDay()) ? 'Yesterday' : 'Since '.$from->format('l'),
            collect($news)->filter()->map(fn (int $count, string $what): string => $count.' '.str($what)->before(' ')->plural($count).' '.str($what)->after(' '))->values()->all(),
        );
    }

    /**
     * @param  Collection<int, array{key: string, label: string, priority: string, count: int, url: string|null}>  $items
     * @return list<string>
     */
    private function lateItems(Collection $items): array
    {
        $more = $items->count() - self::MOST_LATE_ITEMS;

        return [
            ...$this->counts($items->take(self::MOST_LATE_ITEMS)),
            ...($more > 0 ? ["and {$more} more on the dashboard"] : []),
        ];
    }

    /**
     * @param  Collection<int, array{key: string, label: string, priority: string, count: int, url: string|null}>  $items
     * @return list<string>
     */
    private function counts(Collection $items): array
    {
        return $items->map(fn (array $item): string => lcfirst($item['label'])." ({$item['count']})")->values()->all();
    }

    /**
     * @param  array<string, int>  $counts  by what is counted, in the singular
     * @return list<string>
     */
    private function worded(array $counts): array
    {
        return collect($counts)->filter()->map(fn (int $count, string $what): string => $count.' '.str($what)->plural($count))->values()->all();
    }

    /**
     * @param  list<string>  $items
     */
    private function sentence(string $about, array $items): ?string
    {
        return $items !== [] ? "{$about}: ".implode(', ', $items).'.' : null;
    }
}
