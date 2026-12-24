<?php

namespace App\Services\Notices;

use App\Enums\AssetRequestStatus;
use App\Enums\HireSeparationStatus;
use App\Events\HireSeparationUpdated;
use App\Events\JoiningAssetsChanged;
use App\Filament\Pages\EmployeeAssets;
use App\Models\CandidateJoining;
use App\Models\HireSeparation;
use App\Models\JoiningAssetRequest;
use App\Models\User;
use App\Services\Metrics\MetricPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Who hears what about a new joiner's assets (owner's request, 2026-12-22). The asset team is asked, reminded, and
 * told when the joining date moves, when someone joins before the assets are ready, and when the person will not join
 * after all; later, when anybody RMS hired leaves (raised in RMS or in HumIQ, with or without assets recorded), when
 * HumIQ moves the last working day, and when the person stays after all. The recruiter who follows the joining (and whoever asked, if somebody else) hears the asset team's answer.
 * Never the pay, the candidate's contact details or their documents: the asset team sees only who joins, where and when.
 */
class AssetNotices
{
    public const string CATEGORY = 'Assets';

    /**
     * What a notice about a request reads: the joiner, their position and team, who follows the joining.
     *
     * @var list<string>
     */
    public const array RELATIONS = [
        'joining.candidateApplication.candidate', 'joining.candidateApplication.requisition.designation', 'joining.candidateApplication.requisition.department',
        'joining.candidateApplication.requisition.location', 'joining.candidateApplication.recruiter.user', 'requestedBy', 'goAheadBy',
    ];

    public function __construct(
        private readonly StaffNotices $notices,
        private readonly StaffAudience $audience,
    ) {}

    public function changed(int $requestId, string $change, ?int $actorUserId): void
    {
        $request = JoiningAssetRequest::query()->with(self::RELATIONS)->find($requestId);

        if ($request === null || $request->joining?->candidateApplication === null) {
            return;
        }

        $joining = $request->joining;
        $name = self::name($joining);

        match ($change) {
            JoiningAssetsChanged::RAISED => $this->toAssetTeam(
                $request,
                'Assets to prepare for a new joiner',
                self::joinerLine($joining).' Asked for: '.$request->itemSummary().'.',
                'info',
                "assets-raised-{$request->id}",
                $actorUserId,
                byEmail: true,
            ),
            JoiningAssetsChanged::CHANGED => $this->toAssetTeam(
                $request,
                'Asset request changed',
                "The assets asked for {$name} are now: {$request->itemSummary()}.".($request->status === AssetRequestStatus::Requested && $request->answered_at === null ? ' Please say when they are ready.' : ''),
                'info',
                "assets-changed-{$request->id}-{$request->updated_at?->timestamp}",
                $actorUserId,
            ),
            JoiningAssetsChanged::GO_AHEAD => $this->toAssetTeam(
                $request,
                'Joining before the assets are ready',
                "{$name} may join on {$joining->expected_doj?->format('d M Y')} before the assets are ready: ".($request->goAheadBy?->name ?? 'HR').' let it go ahead.'
                    .StaffNotices::reason($request->go_ahead_reason).' The assets are still needed.',
                'warning',
                "assets-go-ahead-{$request->id}",
                $actorUserId,
                byEmail: true,
            ),
            JoiningAssetsChanged::REVOKED => $this->toAssetTeam(
                $request,
                'New joiner not joining: request revoked',
                "{$name} will not join after all".($request->revoked_reason !== null ? " ({$request->revoked_reason})" : '').'. Stop preparing their assets and take back anything already given.',
                'danger',
                "assets-revoked-{$request->id}",
                $actorUserId,
                byEmail: true,
            ),
            JoiningAssetsChanged::DATE_MOVED => $this->toAssetTeam(
                $request,
                'Joining date changed',
                "{$name} now joins on {$joining->expected_doj?->format('d M Y')}.".($request->status === AssetRequestStatus::Ready ? ' The assets are marked ready.' : ' Please have the assets ready by then.'),
                'warning',
                "assets-date-{$request->id}-{$joining->expected_doj?->toDateString()}",
                $actorUserId,
            ),
            JoiningAssetsChanged::READY => $this->toRecruiters(
                $request,
                'Assets ready',
                "The asset team has {$name}'s assets ready".($joining->isToCome() ? ' for '.$joining->expected_doj?->format('d M Y').'. You can complete the joining.' : '.'),
                'success',
                "assets-ready-{$request->id}-{$request->answered_at?->timestamp}",
                $actorUserId,
            ),
            JoiningAssetsChanged::NOT_READY => $this->notReady($request, $actorUserId),
            default => null,
        };
    }

    /**
     * A hire left, or will: the asset team collects what it gave, if it prepared assets for them (a request not revoked).
     * Never the remarks of the separation.
     */
    public function separationChanged(int $separationId, string $change, ?int $actorUserId, ?string $previousLastWorkingDay = null): void
    {
        $separation = HireSeparation::query()
            ->with(['joining.candidateApplication.candidate.humiqEmployeeLink', 'joining.candidateApplication.candidate.employee', 'joining.assetRequest'])
            ->find($separationId);
        $joining = $separation?->joining;

        if ($joining?->candidateApplication === null) {
            return;
        }

        $request = $joining->assetRequest?->status === AssetRequestStatus::Revoked ? null : $joining->assetRequest;
        $about = $request ?? EmployeeAssets::getUrl(['tab' => EmployeeAssets::LEAVING]);
        $code = $joining->employeeCode();
        $name = self::name($joining);
        $who = $code !== null ? "{$name} ({$code})" : $name;
        $lastDay = $separation->last_working_day;

        match ($change) {
            HireSeparationUpdated::RAISED => $this->toAssetTeam(
                $about,
                'Joiner leaving: collect their assets',
                $who.($lastDay->toDateString() >= MetricPeriod::now()->toDateString() ? ' leaves on ' : ' left on ').$lastDay->format('d M Y')
                    ." ({$separation->kindLabel()}). Separation: {$separation->status->label()}. "
                    .($request !== null ? 'Collect what was given: '.implode('; ', $request->itemLines()).'.' : 'No assets were handed over through RMS: collect whatever they hold.'),
                'warning',
                "assets-leaving-{$separation->id}",
                $actorUserId,
                byEmail: true,
            ),
            HireSeparationUpdated::DATE_CHANGED => $separation->status->isLive() ? $this->toAssetTeam(
                $about,
                'Last working day changed',
                "{$who}'s last working day moved"
                    .($previousLastWorkingDay !== null ? ' from '.Carbon::parse($previousLastWorkingDay)->format('d M Y') : '')
                    ." to {$lastDay->format('d M Y')}. Collect their assets by then.",
                'warning',
                "assets-leaving-{$separation->id}-{$lastDay->toDateString()}",
                $actorUserId,
            ) : null,
            HireSeparationUpdated::REJECTED, HireSeparationUpdated::WITHDRAWN => $this->toAssetTeam(
                $about,
                'Joiner stays: separation called off',
                "{$who} stays: the separation was ".($separation->status === HireSeparationStatus::Rejected ? 'not approved by HumIQ' : 'withdrawn').'. Leave their assets with them.',
                'info',
                "assets-stays-{$separation->id}",
                $actorUserId,
                byEmail: true,
            ),
            default => null,
        };
    }

    /**
     * The joining is days away and the assets are still not ready: the asset team is reminded each day until it is.
     */
    public function dueSoon(JoiningAssetRequest $request, string $today): void
    {
        $joining = $request->joining;
        $days = (int) Carbon::parse($today)->diffInDays(Carbon::parse($joining->expected_doj->toDateString()));
        $when = match ($days) {
            0 => 'today',
            1 => 'tomorrow',
            default => "in {$days} days",
        };

        $this->toAssetTeam(
            $request,
            'Assets still to prepare',
            self::name($joining)." joins {$when} ({$joining->expected_doj->format('d M Y')}) and the assets are not ready yet: {$request->itemSummary()}.",
            'warning',
            "assets-due-{$request->id}-{$today}",
            null,
        );
    }

    /**
     * The date the asset team gave has passed and the assets are still not ready: told once for that date.
     */
    public function pastPromisedDate(JoiningAssetRequest $request): void
    {
        $this->toAssetTeam(
            $request,
            'Assets past the date you gave',
            'You expected to have '.self::name($request->joining)."'s assets ready by {$request->ready_expected_on->format('d M Y')}. Say they are ready, or give a new date.",
            'warning',
            "assets-overdue-{$request->id}-{$request->ready_expected_on->toDateString()}",
            null,
        );
    }

    /**
     * "Asha Rao joins as Sales Executive (Sales, Noida) on 05 Jan 2027, reporting to Ravi Kumar."
     */
    public static function joinerLine(CandidateJoining $joining): string
    {
        $requisition = $joining->candidateApplication?->requisition;
        $team = collect([$requisition?->department?->name, $requisition?->location?->name])->filter()->implode(', ');
        $manager = $joining->managerOnJoining()?->fullName();

        return self::name($joining)
            .($requisition?->designation !== null ? " joins as {$requisition->designation->name}" : ' joins')
            .($team !== '' ? " ({$team})" : '')
            .' on '.$joining->expected_doj?->format('d M Y')
            .($manager !== null ? ", reporting to {$manager}." : '.');
    }

    /**
     * The asset team: everybody who prepares assets, except those who hold it only as part of every permission (CHRO).
     *
     * @return Collection<int, User>
     */
    public function assetTeam(): Collection
    {
        return $this->audience->assetTeam();
    }

    private function notReady(JoiningAssetRequest $request, ?int $actorUserId): void
    {
        $joining = $request->joining;
        $lateForJoining = $joining->isToCome() && $request->ready_expected_on !== null && $joining->expected_doj !== null
            && $request->ready_expected_on->toDateString() > $joining->expected_doj->toDateString();

        $this->toRecruiters(
            $request,
            'Assets not ready yet',
            'The asset team cannot have '.self::name($joining)."'s assets ready yet.".StaffNotices::reason($request->not_ready_reason)
                .' Expected by '.$request->ready_expected_on?->format('d M Y').'.'
                .($lateForJoining ? " That is after the joining date ({$joining->expected_doj->format('d M Y')}): move the date, or ask someone who may let the person join first." : ''),
            'warning',
            "assets-not-ready-{$request->id}-{$request->answered_at?->timestamp}",
            $actorUserId,
            byEmail: $lateForJoining,
        );
    }

    /**
     * @param  JoiningAssetRequest|string  $about  the request, or the list a leaver without one is on
     */
    private function toAssetTeam(JoiningAssetRequest|string $about, string $title, string $body, string $color, string $key, ?int $actorUserId, bool $byEmail = false): void
    {
        $this->notices->tell($this->assetTeam(), self::CATEGORY, $title, $body, $color, $about, $key, $actorUserId, alsoByEmail: $byEmail);
    }

    private function toRecruiters(JoiningAssetRequest $request, string $title, string $body, string $color, string $key, ?int $actorUserId, bool $byEmail = false): void
    {
        $joining = $request->joining;
        $people = collect([$joining->candidateApplication->recruiter?->user, $request->requestedBy])
            ->filter(fn (?User $user): bool => $user !== null && $user->can('view', $joining));

        $this->notices->tell($people, self::CATEGORY, $title, $body, $color, $joining, $key, $actorUserId, alsoByEmail: $byEmail);
    }

    private static function name(CandidateJoining $joining): string
    {
        return $joining->candidateApplication?->candidate?->full_name ?? 'The new joiner';
    }
}
