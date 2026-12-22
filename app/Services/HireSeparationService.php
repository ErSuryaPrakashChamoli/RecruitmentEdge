<?php

namespace App\Services;

use App\Enums\HireSeparationAlert;
use App\Enums\HireSeparationSource;
use App\Enums\HireSeparationStatus;
use App\Enums\HumiqJoiningStatus;
use App\Enums\JoiningStatus;
use App\Enums\SeparationReason;
use App\Events\HireSeparationUpdated;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\HireSeparation;
use App\Models\HumiqEmployeeLink;
use App\Models\IntegrationOutboxEvent;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqOutbox;
use App\Services\Lifecycle\RowLock;
use App\Services\Metrics\MetricPeriod;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Separations of hires (owner, 2026-12-22), the only writer of hire_separations. A person who joined through RMS and
 * has left is separated either way:
 *
 * - raise(): in RMS, by whoever may (separations.raise) for a hire they can see. When HumIQ has the employee, it goes to
 *   HumIQ's HR for approval (separation.raised, written in the same transaction): on approval HumIQ closes the
 *   employment at once and settles the full and final. Without a HumIQ employee it is only recorded here.
 * - withdraw(): RMS takes back its own separation while HumIQ has not acted on it (separation.withdrawn).
 * - the HumIQ side (HumiqSeparations, from HumIQ's signed webhooks): HumIQ started the exit (approving RMS's request, or
 *   raised in HumIQ itself), turned RMS's request down, withdrew the exit, moved its last working day or closed the
 *   employment; or HumIQ did not take RMS's request at all.
 *
 * How early the person left (the alert) is worked out from the joining day and the last working day, again whenever
 * the last working day moves. Who is told is SeparationNotices' part (HireSeparationUpdated, after commit). Every
 * change also brings the hire's incentives in line with their rule's retention and attrition clauses
 * (IncentiveAttritionService), in the same transaction.
 */
class HireSeparationService
{
    public function __construct(
        private readonly SequenceCodeGenerator $codes,
        private readonly HumiqOutbox $outbox,
        private readonly IncentiveAttritionService $incentives,
    ) {}

    /**
     * @param  array{last_working_day: mixed, reason: mixed, remarks?: string|null}  $data
     */
    public function raise(CandidateJoining $joining, User $actor, array $data): HireSeparation
    {
        if (! $actor->can('raise', [HireSeparation::class, $joining])) {
            throw new DomainException('Raising a separation needs the "Raise separations" permission, for a hire you can see.');
        }

        $reason = $data['reason'] instanceof SeparationReason ? $data['reason'] : SeparationReason::tryFrom((string) ($data['reason'] ?? ''));

        if ($reason === null) {
            throw new DomainException('Choose why the person left.');
        }

        $lastDay = self::date($data['last_working_day'] ?? null) ?? throw new DomainException('Give the last working day.');
        $remarks = trim((string) ($data['remarks'] ?? '')) ?: null;

        return DB::transaction(function () use ($joining, $actor, $reason, $lastDay, $remarks): HireSeparation {
            RowLock::key(CandidateApplication::class, (int) $joining->candidate_application_id);
            /** @var CandidateJoining $joining */
            $joining = RowLock::fresh($joining);

            if ($joining->status !== JoiningStatus::Joined || $joining->actual_doj === null) {
                throw new DomainException('Only a person who has joined can be separated.');
            }

            $this->assertLastDay($joining->actual_doj, $lastDay);

            if (HireSeparation::query()->live()->where('candidate_joining_id', $joining->id)->exists()) {
                throw new DomainException('A separation is already recorded for this person.');
            }

            $connection = HumiqConnectionService::current();
            $link = $connection !== null ? $this->humiqEmployee((int) $connection->id, (int) $joining->candidate_application_id) : null;
            $application = $joining->candidateApplication;

            $separation = HireSeparation::query()->create([
                'reference' => $this->codes->next('SEP'),
                'candidate_joining_id' => $joining->id,
                'candidate_application_id' => $application->id,
                'candidate_id' => $application->candidate_id,
                'source' => HireSeparationSource::Rms,
                'status' => $link !== null ? HireSeparationStatus::AwaitingHumiq : HireSeparationStatus::Recorded,
                'reason' => $reason,
                'remarks' => $remarks !== null ? mb_substr($remarks, 0, 1000) : null,
                ...self::timing($joining->actual_doj, $lastDay),
                'raised_by' => $actor->id,
                'raised_by_name' => $actor->name,
                'raised_at' => now(),
            ]);

            if ($link !== null) {
                $this->outbox->separationRaised($connection, $separation, $link, $actor);
            }

            $this->incentives->syncApplication((int) $separation->candidate_application_id);
            HireSeparationUpdated::dispatch((int) $separation->id, HireSeparationUpdated::RAISED, (int) $actor->id);

            return $separation;
        });
    }

    public function withdraw(HireSeparation $separation, User $actor, string $reason): HireSeparation
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new DomainException('Say why the separation is withdrawn.');
        }

        return DB::transaction(function () use ($separation, $actor, $reason): HireSeparation {
            RowLock::key(CandidateApplication::class, (int) $separation->candidate_application_id);
            /** @var HireSeparation $separation */
            $separation = RowLock::fresh($separation);

            if (! $actor->can('withdraw', $separation)) {
                throw new DomainException($separation->status->isWithdrawable()
                    ? 'Withdrawing a separation needs the "Raise separations" permission, for a hire you can see.'
                    : 'HumIQ has already acted on this separation: ask HumIQ\'s HR to withdraw the exit there.');
            }

            $wasSent = $separation->status === HireSeparationStatus::AwaitingHumiq;
            $separation->update([
                'status' => HireSeparationStatus::Withdrawn,
                'withdrawn_by' => $actor->id,
                'withdrawn_at' => now(),
                'withdrawal_reason' => mb_substr($reason, 0, 500),
            ]);

            $connection = HumiqConnectionService::current();
            $link = $wasSent && $connection !== null ? $this->humiqEmployee((int) $connection->id, (int) $separation->candidate_application_id) : null;

            if ($link !== null) {
                $this->outbox->separationWithdrawn($connection, $separation, $link, $actor);
            }

            $this->incentives->syncApplication((int) $separation->candidate_application_id);
            HireSeparationUpdated::dispatch((int) $separation->id, HireSeparationUpdated::WITHDRAWN, (int) $actor->id);

            return $separation;
        });
    }

    /**
     * HumIQ started the exit: it approved RMS's request ($rmsReference), or it was raised in HumIQ. A separation RMS
     * already holds for the person is carried on; otherwise one is recorded and everybody concerned is told.
     *
     * @param  array{number: string, rms_reference: ?string, type: ?string, last_working_day: Carbon, raised_by: ?string, completed: bool}  $exit
     * @return array{outcome: string, reference: string}
     */
    public function startedInHumiq(HumiqEmployeeLink $link, array $exit, Carbon $occurredAt): array
    {
        $joining = $this->joinedHire($link);

        return DB::transaction(function () use ($joining, $exit, $occurredAt): array {
            RowLock::key(CandidateApplication::class, (int) $joining->candidate_application_id);

            $separation = $this->forExit($joining, $exit['number'], $exit['rms_reference'])
                ?? HireSeparation::query()->live()->where('candidate_joining_id', $joining->id)->latest('id')->first();
            $status = $exit['completed'] ? HireSeparationStatus::Completed : HireSeparationStatus::InProgress;

            if ($separation !== null) {
                $separation = RowLock::fresh($separation);

                if ($this->isStale($separation, $occurredAt) || $separation->status === HireSeparationStatus::Completed) {
                    return ['outcome' => 'stale', 'reference' => $separation->reference];
                }

                $approved = $separation->source === HireSeparationSource::Rms && $separation->humiq_exit_number === null;
                $separation->update([
                    'status' => $status,
                    'humiq_exit_number' => $exit['number'],
                    'humiq_type' => $exit['type'],
                    ...self::timing($separation->joined_on, $exit['last_working_day']),
                    'humiq_updated_at' => $occurredAt,
                    'decided_at' => $separation->decided_at ?? now(),
                    'completed_at' => $exit['completed'] ? now() : null,
                ]);

                $this->incentives->syncApplication((int) $separation->candidate_application_id);

                if ($approved) {
                    HireSeparationUpdated::dispatch((int) $separation->id, $exit['completed'] ? HireSeparationUpdated::COMPLETED : HireSeparationUpdated::APPROVED);
                }

                return ['outcome' => $approved ? 'approved' : 'updated', 'reference' => $separation->reference];
            }

            $application = $joining->candidateApplication;
            $separation = HireSeparation::query()->create([
                'reference' => $this->codes->next('SEP'),
                'candidate_joining_id' => $joining->id,
                'candidate_application_id' => $application->id,
                'candidate_id' => $application->candidate_id,
                'source' => HireSeparationSource::Humiq,
                'status' => $status,
                'reason' => SeparationReason::fromHumiqType($exit['type']),
                'humiq_type' => $exit['type'],
                ...self::timing($joining->actual_doj, $exit['last_working_day']),
                'raised_by_name' => $exit['raised_by'],
                'raised_at' => $occurredAt,
                'humiq_exit_number' => $exit['number'],
                'humiq_updated_at' => $occurredAt,
                'decided_at' => now(),
                'completed_at' => $exit['completed'] ? now() : null,
            ]);

            $this->incentives->syncApplication((int) $separation->candidate_application_id);
            HireSeparationUpdated::dispatch((int) $separation->id, HireSeparationUpdated::RAISED);

            return ['outcome' => 'recorded', 'reference' => $separation->reference];
        });
    }

    /**
     * HumIQ's HR turned RMS's request down.
     *
     * @return array{outcome: string, reference: ?string}
     */
    public function rejectedInHumiq(HumiqEmployeeLink $link, string $rmsReference, ?string $note, Carbon $occurredAt): array
    {
        return $this->settle($link, null, $rmsReference, $occurredAt, function (HireSeparation $separation) use ($note, $occurredAt): ?string {
            if ($separation->status !== HireSeparationStatus::AwaitingHumiq) {
                return null;
            }

            $separation->update(['status' => HireSeparationStatus::Rejected, 'humiq_note' => self::note($note), 'humiq_updated_at' => $occurredAt, 'decided_at' => now()]);

            return HireSeparationUpdated::REJECTED;
        });
    }

    /**
     * The exit was withdrawn in HumIQ: the person stays.
     *
     * @return array{outcome: string, reference: ?string}
     */
    public function withdrawnInHumiq(HumiqEmployeeLink $link, ?string $exitNumber, ?string $rmsReference, Carbon $occurredAt): array
    {
        return $this->settle($link, $exitNumber, $rmsReference, $occurredAt, function (HireSeparation $separation) use ($occurredAt): ?string {
            if (! $separation->status->isLive() || $separation->status === HireSeparationStatus::Completed) {
                return null;
            }

            $separation->update(['status' => HireSeparationStatus::Withdrawn, 'withdrawn_at' => now(), 'withdrawal_reason' => 'Withdrawn in HumIQ.', 'humiq_updated_at' => $occurredAt]);

            return HireSeparationUpdated::WITHDRAWN;
        });
    }

    /**
     * HumIQ moved the last working day: how early the person left follows it. Staff are not told again; a day that
     * really moved is announced as DATE_CHANGED, with the day before it, for whoever must act on the date.
     *
     * @return array{outcome: string, reference: ?string}
     */
    public function dateChangedInHumiq(HumiqEmployeeLink $link, string $exitNumber, Carbon $lastWorkingDay, Carbon $occurredAt): array
    {
        return $this->settle($link, $exitNumber, null, $occurredAt, function (HireSeparation $separation) use ($lastWorkingDay, $occurredAt): ?string {
            $previous = $separation->last_working_day->toDateString();
            $separation->update([...self::timing($separation->joined_on, $lastWorkingDay), 'humiq_updated_at' => $occurredAt]);

            if ($previous !== $lastWorkingDay->toDateString()) {
                HireSeparationUpdated::dispatch((int) $separation->id, HireSeparationUpdated::DATE_CHANGED, null, $previous);
            }

            return null;
        }, 'date_changed');
    }

    /**
     * HumIQ closed the employment (the exit is complete, the full and final settled).
     *
     * @param  array{number: string, rms_reference: ?string, type: ?string, last_working_day: Carbon, raised_by: ?string, completed: bool}  $exit
     * @return array{outcome: string, reference: ?string}
     */
    public function completedInHumiq(HumiqEmployeeLink $link, array $exit, Carbon $occurredAt): array
    {
        $joining = $this->joinedHire($link);

        if ($this->forExit($joining, $exit['number'], $exit['rms_reference']) === null) {
            return $this->startedInHumiq($link, ['completed' => true] + $exit, $occurredAt);
        }

        return $this->settle($link, $exit['number'], $exit['rms_reference'], $occurredAt, function (HireSeparation $separation) use ($exit, $occurredAt): ?string {
            if ($separation->status === HireSeparationStatus::Completed) {
                return null;
            }

            $separation->update([
                'status' => HireSeparationStatus::Completed,
                ...self::timing($separation->joined_on, $exit['last_working_day']),
                'humiq_updated_at' => $occurredAt,
                'completed_at' => now(),
            ]);

            return HireSeparationUpdated::COMPLETED;
        });
    }

    /**
     * HumIQ did not take RMS's request: it refused the event, or it could not be delivered. The person may raise it again.
     */
    public function notReceivedByHumiq(IntegrationOutboxEvent $event, ?string $message): void
    {
        if ($event->aggregate_type !== 'separation') {
            return;
        }

        DB::transaction(function () use ($event, $message): void {
            $separation = HireSeparation::query()->find($event->aggregate_id);

            if ($separation === null) {
                return;
            }

            RowLock::key(CandidateApplication::class, (int) $separation->candidate_application_id);
            $separation = RowLock::fresh($separation);

            if ($separation->status !== HireSeparationStatus::AwaitingHumiq) {
                return;
            }

            $separation->update([
                'status' => HireSeparationStatus::Rejected,
                'humiq_note' => self::note('HumIQ did not take it'.($message !== null && trim($message) !== '' ? ': '.trim($message) : '.')),
                'humiq_updated_at' => now(),
            ]);

            $this->incentives->syncApplication((int) $separation->candidate_application_id);
            HireSeparationUpdated::dispatch((int) $separation->id, HireSeparationUpdated::NOT_RECEIVED);
        });
    }

    /**
     * The last working day must fall between the joining day and today (the person has left).
     */
    public function assertLastDay(Carbon $joinedOn, Carbon $lastDay): void
    {
        if ($lastDay->toDateString() < $joinedOn->toDateString()) {
            throw new DomainException('The last working day cannot be before the joining day ('.$joinedOn->format('d M Y').').');
        }

        if ($lastDay->toDateString() > MetricPeriod::now()->toDateString()) {
            throw new DomainException('The last working day must be today or earlier: raise the separation once the person has left.');
        }
    }

    /**
     * The HumIQ employee of this hire, unless HumIQ reported they never joined.
     */
    public function humiqEmployee(int $connectionId, int $applicationId): ?HumiqEmployeeLink
    {
        return HumiqEmployeeLink::query()->where('integration_connection_id', $connectionId)->where('candidate_application_id', $applicationId)
            ->where('joining_status', '!=', HumiqJoiningStatus::NotJoined->value)->first();
    }

    /**
     * @param  callable(HireSeparation): ?string  $apply  returns the change to announce, if any (a moved date announces itself, with the day before it)
     * @return array{outcome: string, reference: ?string}
     */
    private function settle(HumiqEmployeeLink $link, ?string $exitNumber, ?string $rmsReference, Carbon $occurredAt, callable $apply, string $outcome = 'applied'): array
    {
        $joining = $this->joinedHire($link);

        return DB::transaction(function () use ($joining, $exitNumber, $rmsReference, $occurredAt, $apply, $outcome): array {
            RowLock::key(CandidateApplication::class, (int) $joining->candidate_application_id);
            $separation = $this->forExit($joining, $exitNumber, $rmsReference);

            // An exit RMS never heard of (it was turned down, withdrawn or moved before RMS was told) leaves nothing to change.
            if ($separation === null) {
                return ['outcome' => 'unknown_exit', 'reference' => null];
            }

            $separation = RowLock::fresh($separation);

            if ($this->isStale($separation, $occurredAt)) {
                return ['outcome' => 'stale', 'reference' => $separation->reference];
            }

            $change = $apply($separation);
            $this->incentives->syncApplication((int) $separation->candidate_application_id);

            if ($change !== null) {
                HireSeparationUpdated::dispatch((int) $separation->id, $change);
            }

            return ['outcome' => $outcome, 'reference' => $separation->reference];
        });
    }

    /**
     * The separation HumIQ's exit is about: by HumIQ's exit number, else by the RMS reference HumIQ echoes, within this hire.
     */
    private function forExit(CandidateJoining $joining, ?string $exitNumber, ?string $rmsReference): ?HireSeparation
    {
        $query = HireSeparation::query()->where('candidate_joining_id', $joining->id);

        return ($exitNumber !== null ? (clone $query)->where('humiq_exit_number', $exitNumber)->first() : null)
            ?? ($rmsReference !== null ? (clone $query)->where('reference', $rmsReference)->first() : null);
    }

    /**
     * The joined hire behind a HumIQ employee.
     */
    private function joinedHire(HumiqEmployeeLink $link): CandidateJoining
    {
        $joining = CandidateJoining::query()->where('candidate_application_id', $link->candidate_application_id)->latest('id')->first();

        if ($joining === null || $joining->status !== JoiningStatus::Joined || $joining->actual_doj === null) {
            throw new DomainException("HumIQ reports an exit for {$link->humiq_employee_code}, but RMS does not show the person as joined. Mark the joining as joined, then process this webhook again.");
        }

        return $joining;
    }

    private function isStale(HireSeparation $separation, Carbon $occurredAt): bool
    {
        return $separation->humiq_updated_at !== null && $occurredAt->lt($separation->humiq_updated_at);
    }

    /**
     * @return array{joined_on: string, last_working_day: string, days_served: int, alert: HireSeparationAlert}
     */
    private static function timing(Carbon $joinedOn, Carbon $lastDay): array
    {
        return [
            'joined_on' => $joinedOn->toDateString(),
            'last_working_day' => $lastDay->toDateString(),
            'days_served' => max(0, (int) $joinedOn->copy()->startOfDay()->diffInDays($lastDay->copy()->startOfDay())),
            'alert' => HireSeparationAlert::for($joinedOn, $lastDay),
        ];
    }

    private static function date(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return Carbon::createFromFormat('!Y-m-d', $value->toDateString());
        }

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? Carbon::createFromFormat('!Y-m-d', substr($value, 0, 10)) : null;
    }

    private static function note(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note !== '' ? mb_substr($note, 0, 500) : null;
    }
}
