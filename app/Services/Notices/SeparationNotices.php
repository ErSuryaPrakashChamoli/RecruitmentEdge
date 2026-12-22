<?php

namespace App\Services\Notices;

use App\Enums\HireSeparationAlert;
use App\Enums\HireSeparationSource;
use App\Enums\HireSeparationStatus;
use App\Events\HireSeparationUpdated;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\HireSeparation;
use App\Models\User;
use App\Services\HierarchyService;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use Illuminate\Support\Collection;

/**
 * Who hears that a hire has left (owner, 2026-12-22), raised in RMS or in HumIQ:
 *
 * - when it is raised, and when it is withdrawn: the recruiter and the hiring manager named on the requisition (so the
 *   recruiter hears what a hiring manager raised, and the other way round), the managers above both, and the people above
 *   and below whoever raised it, as far as they may open the separation. A high alert (left within 10 days) goes by email
 *   too; a medium or normal one stays under the bell, with its priority;
 * - what HumIQ did with it afterwards (approved, not approved or not received, employment closed): whoever raised it,
 *   the recruiter and the hiring manager.
 *
 * Nobody is told what they did themselves. A notice never repeats the remarks: they go to HumIQ's HR only.
 */
class SeparationNotices
{
    private const string CATEGORY = 'Separation';

    public function __construct(
        private readonly StaffNotices $notices,
        private readonly StaffAudience $audience,
        private readonly HierarchyService $hierarchy,
    ) {}

    public function announce(HireSeparationUpdated $event): void
    {
        $separation = HireSeparation::query()->with(['candidate', 'candidateApplication.requisition', 'candidateApplication.recruiter', 'raisedBy'])->find($event->separationId);
        $application = $separation?->candidateApplication;

        if ($separation === null || $application === null) {
            return;
        }

        $name = (string) $separation->candidate?->full_name;
        $wide = in_array($event->change, [HireSeparationUpdated::RAISED, HireSeparationUpdated::WITHDRAWN], true);
        $people = $wide ? $this->concerned($separation, $application) : $this->owners($separation, $application);

        [$title, $body, $color] = match ($event->change) {
            HireSeparationUpdated::RAISED => [$this->raisedTitle($separation, $name), $this->raisedBody($separation, $application, $name), $separation->alert->color()],
            HireSeparationUpdated::APPROVED => ['Separation approved by HumIQ', "{$name}: HumIQ has opened exit {$separation->humiq_exit_number}. The employment closes on {$separation->last_working_day->format('d M Y')} and the full and final settlement follows.", 'info'],
            HireSeparationUpdated::REJECTED => ['Separation not approved by HumIQ', "{$name}: HumIQ's HR did not approve the separation".StaffNotices::reason($separation->humiq_note).' Speak to HR, and raise it again if the person has left.', 'danger'],
            HireSeparationUpdated::NOT_RECEIVED => ['HumIQ did not take the separation', "{$name}: ".($separation->humiq_note ?? 'HumIQ did not take it.').' Raise it again once that is fixed, or tell HumIQ\'s HR directly.', 'danger'],
            HireSeparationUpdated::WITHDRAWN => ['Separation withdrawn', "{$name} is not leaving after all: the separation was withdrawn ".($separation->withdrawnBy !== null ? "in RMS by {$separation->withdrawnBy->name}" : 'in HumIQ').'.'.($separation->withdrawnBy !== null ? StaffNotices::reason($separation->withdrawal_reason) : ''), 'gray'],
            HireSeparationUpdated::COMPLETED => ["Employment closed: {$name}", "HumIQ has completed exit {$separation->humiq_exit_number}: the employment is closed and the full and final settled.", 'success'],
            default => [null, null, null],
        };

        if ($title === null) {
            return;
        }

        $this->notices->tell(
            $people,
            self::CATEGORY,
            $title,
            $body,
            $color,
            $separation,
            "hire-separation-{$separation->id}-{$event->change}",
            $event->actorUserId,
            $event->change === HireSeparationUpdated::RAISED ? $separation->alert->priority() : null,
            alsoByEmail: $event->change === HireSeparationUpdated::RAISED && $separation->alert === HireSeparationAlert::High,
        );
    }

    /**
     * The recruiter, the hiring manager, the managers above both and the people above and below whoever raised it,
     * the last three only as far as they may open the separation.
     *
     * @return Collection<int, User>
     */
    public function concerned(HireSeparation $separation, CandidateApplication $application): Collection
    {
        $raiser = $separation->raisedBy?->employee_id;
        $line = collect([$application->recruiter_id, $application->requisition?->hiring_manager_id])->filter()
            ->flatMap(fn (int|string $id): Collection => $this->hierarchy->managementChainOf((int) $id)->pluck('id'));

        if ($raiser !== null) {
            $line = $line->merge($this->hierarchy->managementChainOf((int) $raiser)->pluck('id'))
                ->merge($this->hierarchy->descendantIdsOf((int) $raiser));
        }

        $others = $this->audience->employees($line)->filter(fn (User $user): bool => $user->can('view', $separation));

        return $this->owners($separation, $application)->merge($others)->unique('id')->values();
    }

    /**
     * Whoever raised it, the recruiter and the hiring manager named on the requisition.
     *
     * @return Collection<int, User>
     */
    public function owners(HireSeparation $separation, CandidateApplication $application): Collection
    {
        return $this->audience->employees([$application->recruiter_id, $application->requisition?->hiring_manager_id])
            ->when($separation->raisedBy !== null, fn (Collection $people): Collection => $people->prepend($separation->raisedBy))
            ->unique('id')
            ->values();
    }

    private function raisedTitle(HireSeparation $separation, string $name): string
    {
        $when = match ($separation->days_served) {
            0 => 'on the day they joined',
            1 => '1 day after joining',
            default => "{$separation->days_served} days after joining",
        };

        return ($separation->alert === HireSeparationAlert::Normal ? '' : $separation->alert->label().': ')."{$name} left {$when}";
    }

    private function raisedBody(HireSeparation $separation, CandidateApplication $application, string $name): string
    {
        $raised = $separation->source === HireSeparationSource::Humiq
            ? 'Raised in HumIQ'.($separation->raised_by_name !== null ? " by {$separation->raised_by_name}" : '')
            : 'Raised in RMS by '.($separation->raisedBy->name ?? $separation->raised_by_name ?? 'someone');

        $next = match ($separation->status) {
            HireSeparationStatus::AwaitingHumiq => 'Sent to HumIQ for approval: HR closes the employment and settles the full and final.',
            HireSeparationStatus::Recorded => HumiqConnectionService::current() !== null ? 'Recorded in RMS only: HumIQ has no employee record for this hire.' : '',
            HireSeparationStatus::InProgress => "HumIQ exit {$separation->humiq_exit_number}: the employment closes on the last working day and the full and final settlement follows.",
            HireSeparationStatus::Completed => "HumIQ has closed the employment (exit {$separation->humiq_exit_number}).",
            default => '',
        };

        return trim("{$name}, ".StaffNotices::position($application->requisition)." (recruiter: {$this->recruiterName($application)}), joined on {$separation->joined_on->format('d M Y')}; last working day {$separation->last_working_day->format('d M Y')}. "
            ."Reason: {$separation->kindLabel()}. {$raised}. {$next}");
    }

    private function recruiterName(CandidateApplication $application): string
    {
        $recruiter = $application->recruiter;

        return $recruiter instanceof Employee ? $recruiter->fullName() : 'none';
    }
}
