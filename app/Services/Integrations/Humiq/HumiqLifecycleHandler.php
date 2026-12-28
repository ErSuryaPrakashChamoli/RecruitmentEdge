<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\ConnectionStatus;
use App\Enums\HumiqJoiningStatus;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\HumiqEmployeeLink;
use App\Models\InboundWebhookEvent;
use App\Models\IntegrationConnection;
use App\Models\Offer;
use App\Models\RecruitmentRejectionReason;
use App\Services\CandidateJoiningService;
use App\Services\Integrations\Connections\HumiqConnection;
use App\Services\Integrations\Contracts\InboundWebhookHandler;
use App\Services\Integrations\Handlers\InvalidPayload;
use App\Services\Lifecycle\RowLock;
use App\Services\Metrics\MetricPeriod;
use App\Services\Notices\HandoverNotices;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Applies HumIQ's lifecycle webhooks (envelope `{id, event, occurred_at, tenant, correlation_id,
 * subject, data}`, data `{employee_id, employee_code, …}`) to RMS, on the queue, attributed to the
 * connection (actor kind `integration`):
 *
 * - employee.created: HumIQ created the employee for an RMS hand-over and generated the employee
 *   code → the candidate is linked to that HumIQ employee (id + code). RMS never makes a code. The
 *   candidate is found by the RMS references HumIQ echoes (external_references {candidate,
 *   application, offer} or external_reference), which must name one hand-over; employees HumIQ
 *   created by any other path are ignored. A candidate links to one employee at a time, and an
 *   employee id or code to one candidate. A rejoining candidate (an employee for a new application
 *   once the linked hire is over) is re-linked to the new hire, audited; a second employee while the
 *   linked hire is still open is refused.
 * - employee.joined → the joining is marked Joined (CandidateJoiningService::markJoined) on the
 *   date HumIQ gives, and the link takes the employee code HumIQ made at that moment;
 * - employee.not_joined → a pending joining is closed as a dropout with the connection's chosen
 *   Joining reason (CandidateJoiningService::markDropout);
 * - employee.joining_date_changed (or joining.date_changed) → the pending joining's expected date;
 * - handover.on_hold, handover.rejected, document.correction_requested (contract 1.1) → HumIQ's
 *   acknowledgement of what RMS sent, kept on the event and the hand-over (HumiqAcknowledgements);
 * - employee.separation_started / _rejected / _withdrawn / _date_changed / _completed (contract 1.4) → the separation
 *   of the hire, raised in RMS or in HumIQ (HumiqSeparations).
 *
 * Any other event is acknowledged (2xx at the receiver) and ignored here. When an event about a
 * hand-over cannot be applied, the hand-over is read back from HumIQ's status endpoint at once
 * (HumiqReconciliation::flagDue).
 *
 * The HumIQ status is recorded on the link first (so the candidate page shows it), then RMS's own
 * joining follows. When RMS cannot follow — no accepted offer yet, no reason chosen, the joining
 * already closed differently — the event fails with the reason and an administrator processes it
 * again once that is fixed. Events older than the last one applied are ignored (out of order).
 * Nothing applied here is sent back to HumIQ (HumiqOutbox::withoutRecording).
 */
class HumiqLifecycleHandler implements InboundWebhookHandler
{
    public const string KEY = 'humiq.lifecycle';

    public function __construct(
        private readonly CandidateJoiningService $joinings,
        private readonly HumiqAcknowledgements $acknowledgements,
        private readonly HandoverNotices $notices,
        private readonly HumiqSeparations $separations,
        private readonly HumiqEmployeeCodes $codes,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'HumIQ employee lifecycle';
    }

    public function handle(IntegrationConnection $connection, InboundWebhookEvent $event, array $payload): array
    {
        if ($connection->type !== HumiqConnection::KEY) {
            throw new InvalidPayload('Only a HumIQ connection delivers HumIQ lifecycle events.');
        }

        if ($connection->fresh()?->status !== ConnectionStatus::Active) {
            throw new DomainException('The HumIQ connection is switched off.');
        }

        $type = (string) ($payload['event'] ?? $event->type);
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        if (($payload['test'] ?? false) === true || ($data['sample'] ?? false) === true) {
            throw new InvalidPayload('A HumIQ test event: nothing to apply.');
        }

        $occurredAt = self::instant($payload['occurred_at'] ?? null) ?? $event->received_at ?? now();

        try {
            $result = HumiqOutbox::withoutRecording(fn (): array => match ($type) {
                'employee.created' => $this->created($connection, $data, $type, $occurredAt),
                'employee.joined' => $this->joinedWithCode($connection, $data, $type, $occurredAt),
                'employee.not_joined' => $this->notJoined($connection, $data, $type, $occurredAt),
                'employee.joining_date_changed', 'joining.date_changed' => $this->dateChanged($connection, $data, $type, $occurredAt),
                'handover.on_hold' => $this->acknowledgements->onHold($connection, $data, $type, $occurredAt),
                'handover.rejected' => $this->acknowledgements->rejected($connection, $data, $type, $occurredAt),
                'document.correction_requested' => $this->acknowledgements->correctionRequested($connection, $data, $type, $occurredAt),
                'employee.separation_started' => $this->separations->started($this->requireLink($connection, $data), $data, $occurredAt),
                'employee.separation_rejected' => $this->separations->rejected($this->requireLink($connection, $data), $data, $occurredAt),
                'employee.separation_withdrawn' => $this->separations->withdrawn($this->requireLink($connection, $data), $data, $occurredAt),
                'employee.separation_date_changed' => $this->separations->dateChanged($this->requireLink($connection, $data), $data, $occurredAt),
                'employee.separation_completed' => $this->separations->completed($this->requireLink($connection, $data), $data, $occurredAt),
                default => throw new InvalidPayload("RMS does not act on HumIQ [{$type}] events."),
            });
        } catch (InvalidPayload $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->readBack($connection, $data);

            throw $e;
        }

        // Contract 1.1 §6: HumIQ created, joined or dropped the employee of a hand-over, so the hand-over's
        // own status (upcoming, joined and closed, not joining) is read back now, not at the next daily read.
        // Live rehearsal 2026-12-16: without this the hand-over showed "sent" or "on hold" for up to a day.
        if (in_array($type, ['employee.created', 'employee.joined', 'employee.not_joined'], true) && ($result['outcome'] ?? null) !== 'stale') {
            $this->readBack($connection, $data);
        }

        return ['event' => $type, ...$result];
    }

    /**
     * The hand-over an event is about (by its reference, RMS's application code, or the references on
     * an employee event) is read back from HumIQ now: after an acknowledgement RMS could not apply,
     * and after HumIQ's employee events. Best effort: the next daily read catches a lost one.
     *
     * @param  array<string, mixed>  $data
     */
    private function readBack(IntegrationConnection $connection, array $data): void
    {
        try {
            $references = is_array($data['external_references'] ?? null) ? $data['external_references'] : [];
            $handover = $this->acknowledgements->handoverFor($connection, [
                'handover_reference' => $data['handover_reference'] ?? null,
                'application_id' => $data['application_id'] ?? $references['application'] ?? $references['application_id'] ?? null,
            ], null);

            if ($handover !== null) {
                HumiqReconciliation::flagDue($handover);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function created(IntegrationConnection $connection, array $data, string $type, Carbon $occurredAt): array
    {
        [$employeeId, $code] = $this->employee($data);
        $source = self::text($data['source'] ?? null);

        if ($source !== null && strtolower($source) !== 'rms') {
            throw new InvalidPayload('Not an RMS hand-over (HumIQ source: '.mb_substr($source, 0, 30).').');
        }

        [$candidate, $application, $offer] = $this->target($data);

        if ($candidate === null) {
            if ($this->linkFor($connection, $employeeId, $code) !== null) {
                return ['outcome' => 'already_linked', 'employee_code' => $code];
            }

            throw new InvalidPayload('No RMS candidate matches the references on this HumIQ employee.');
        }

        try {
            return DB::transaction(function () use ($connection, $candidate, $application, $offer, $employeeId, $code, $data, $type, $occurredAt): array {
                RowLock::key(Candidate::class, (int) $candidate->id);
                $existing = HumiqEmployeeLink::query()->where('integration_connection_id', $connection->id)->where('candidate_id', $candidate->id)->first();
                $other = HumiqEmployeeLink::query()->where('integration_connection_id', $connection->id)->where('candidate_id', '!=', $candidate->id)
                    ->where(fn ($query) => $query->where('humiq_employee_id', $employeeId)->orWhere('humiq_employee_code', $code))->first();

                if ($other !== null) {
                    throw new DomainException("HumIQ employee {$code} is already linked to another candidate; it was not linked to {$candidate->candidate_code}.");
                }

                $expected = self::date($data['joining_date'] ?? $data['expected_joining_date'] ?? null);

                // A rejoining candidate: the earlier hire is over and HumIQ made (or reused) an employee for a new application.
                if ($existing !== null && $application !== null && $this->startsNewHire($existing, $application)) {
                    $before = ['employee_code' => $existing->humiq_employee_code, 'humiq_employee_id' => $existing->humiq_employee_id, 'joining_status' => $existing->joining_status->value, 'application_id' => $existing->candidate_application_id];

                    $existing->update([
                        'candidate_application_id' => $application->id,
                        'offer_id' => $offer?->id,
                        'humiq_employee_id' => $employeeId,
                        'humiq_employee_code' => $code,
                        'joining_status' => HumiqJoiningStatus::Upcoming,
                        'joined_on' => null,
                        'expected_joining_date' => $expected?->toDateString(),
                        'last_event_type' => $type,
                        'last_event_at' => $occurredAt,
                    ]);

                    AuditLog::record($candidate, 'humiq_employee_relinked', $before, ['employee_code' => $code, 'humiq_employee_id' => $employeeId, 'application' => $application->application_code, 'offer' => $offer?->offer_code]);

                    return ['outcome' => 'relinked', 'candidate' => $candidate->candidate_code, 'employee_code' => $code];
                }

                if ($existing !== null && $existing->humiq_employee_id !== $employeeId) {
                    throw new DomainException("{$candidate->candidate_code} is already linked to HumIQ employee {$existing->humiq_employee_code}; a second HumIQ employee was not linked.");
                }

                if ($existing !== null) {
                    if ($existing->humiq_employee_code !== $code) {
                        AuditLog::record($candidate, 'humiq_employee_code_changed', ['employee_code' => $existing->humiq_employee_code], ['employee_code' => $code]);
                        $existing->update(['humiq_employee_code' => $code]);
                    }

                    return ['outcome' => 'already_linked', 'candidate' => $candidate->candidate_code, 'employee_code' => $code];
                }

                HumiqEmployeeLink::query()->create([
                    'integration_connection_id' => $connection->id,
                    'candidate_id' => $candidate->id,
                    'candidate_application_id' => $application?->id,
                    'offer_id' => $offer?->id,
                    'humiq_employee_id' => $employeeId,
                    'humiq_employee_code' => $code,
                    'joining_status' => HumiqJoiningStatus::Upcoming,
                    'expected_joining_date' => $expected?->toDateString(),
                    'last_event_type' => $type,
                    'last_event_at' => $occurredAt,
                ]);

                AuditLog::record($candidate, 'humiq_employee_linked', null, ['employee_code' => $code, 'humiq_employee_id' => $employeeId, 'application' => $application?->application_code, 'offer' => $offer?->offer_code]);

                return ['outcome' => 'linked', 'candidate' => $candidate->candidate_code, 'employee_code' => $code];
            });
        } catch (UniqueConstraintViolationException) {
            throw new DomainException("HumIQ employee {$code} could not be linked: the candidate, employee id or code is already linked.");
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function joinedWithCode(IntegrationConnection $connection, array $data, string $type, Carbon $occurredAt): array
    {
        $result = $this->joined($connection, $data, $type, $occurredAt);
        $code = self::text($data['employee_code'] ?? null);

        // HumIQ gives the employee code as its HR marks the person as joined, so this event is the one that brings it.
        if ($code === null || $result['outcome'] === 'stale') {
            return $result;
        }

        $this->codes->follow($this->requireLink($connection, $data), $code);

        return ['employee_code' => $code] + $result;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function joined(IntegrationConnection $connection, array $data, string $type, Carbon $occurredAt): array
    {
        $link = $this->requireLink($connection, $data);
        $date = self::date($data['effective_date'] ?? $data['joining_date'] ?? null) ?? Carbon::createFromFormat('!Y-m-d', MetricPeriod::businessDate($occurredAt));

        if (! $this->advance($link, $type, $occurredAt, ['joining_status' => HumiqJoiningStatus::Joined, 'joined_on' => $date->toDateString()], 'humiq_employee_joined')) {
            return ['outcome' => 'stale', 'employee_code' => $link->humiq_employee_code];
        }

        $joining = $this->joiningFor($link);

        if ($joining?->status === JoiningStatus::Joined) {
            return ['outcome' => 'already_joined', 'employee_code' => $link->humiq_employee_code];
        }

        if ($joining === null) {
            throw new DomainException("HumIQ reports {$link->humiq_employee_code} joined, but RMS has no joining record for the candidate (the offer is not recorded as accepted). Record the acceptance in RMS, then process this webhook again.");
        }

        if (! in_array($joining->status, [JoiningStatus::Expected, JoiningStatus::Confirmed], true)) {
            throw new DomainException("HumIQ reports {$link->humiq_employee_code} joined, but RMS shows the joining as {$joining->status->label()}.");
        }

        // HumIQ reports a fact: the person has joined, whatever step is still open in RMS and assets ready or not.
        $this->joinings->markJoined($joining, $date, isReported: true);

        return ['outcome' => 'joined', 'employee_code' => $link->humiq_employee_code, 'joined_on' => $date->toDateString()];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function notJoined(IntegrationConnection $connection, array $data, string $type, Carbon $occurredAt): array
    {
        $link = $this->requireLink($connection, $data);

        if (! $this->advance($link, $type, $occurredAt, ['joining_status' => HumiqJoiningStatus::NotJoined, 'joined_on' => null], 'humiq_employee_not_joined')) {
            return ['outcome' => 'stale', 'employee_code' => $link->humiq_employee_code];
        }

        $joining = $this->joiningFor($link);

        if ($joining === null || ! in_array($joining->status, [JoiningStatus::Expected, JoiningStatus::Confirmed], true)) {
            return ['outcome' => $joining === null ? 'recorded' : 'already_closed', 'employee_code' => $link->humiq_employee_code];
        }

        $reasonId = $connection->fresh()?->config['not_joined_reason_id'] ?? null;
        $reason = $reasonId !== null ? RecruitmentRejectionReason::query()->whereKey($reasonId)->where('is_active', true)->first() : null;

        if ($reason === null) {
            throw new DomainException('HumIQ reports the candidate will not join. Choose the RMS reason for candidates who do not join on the HumIQ page, then process this webhook again.');
        }

        $this->joinings->markDropout($joining, $reason);

        return ['outcome' => 'not_joined', 'employee_code' => $link->humiq_employee_code];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function dateChanged(IntegrationConnection $connection, array $data, string $type, Carbon $occurredAt): array
    {
        $link = $this->requireLink($connection, $data);
        $date = self::date($data['expected_joining_date'] ?? $data['joining_date'] ?? $data['effective_date'] ?? $data['to'] ?? null)
            ?? throw new InvalidPayload('The joining-date change carries no date.');

        if (! $this->advance($link, $type, $occurredAt, ['expected_joining_date' => $date->toDateString()], 'humiq_joining_date_changed')) {
            return ['outcome' => 'stale', 'employee_code' => $link->humiq_employee_code];
        }

        $joining = $this->joiningFor($link);

        if ($joining === null || ! in_array($joining->status, [JoiningStatus::Expected, JoiningStatus::Confirmed], true)) {
            return ['outcome' => 'recorded', 'employee_code' => $link->humiq_employee_code, 'expected_joining_date' => $date->toDateString()];
        }

        DB::transaction(function () use ($joining, $date): void {
            RowLock::key(CandidateApplication::class, (int) $joining->candidate_application_id);
            RowLock::fresh($joining);

            $previous = $joining->expected_doj;

            if ($previous?->toDateString() !== $date->toDateString()) {
                AuditLog::withReason('Joining date changed in HumIQ', fn () => $joining->update(['expected_doj' => $date->toDateString()]));
                $this->notices->dateChanged($joining, $previous, $date);
            }
        });

        return ['outcome' => 'date_changed', 'employee_code' => $link->humiq_employee_code, 'expected_joining_date' => $date->toDateString()];
    }

    /**
     * Records HumIQ's status on the link (committed on its own, so the candidate page shows it even
     * when RMS cannot follow yet), unless a later event was already applied.
     *
     * @param  array<string, mixed>  $changes
     */
    private function advance(HumiqEmployeeLink $link, string $type, Carbon $occurredAt, array $changes, string $auditAction): bool
    {
        return DB::transaction(function () use ($link, $type, $occurredAt, $changes, $auditAction): bool {
            /** @var HumiqEmployeeLink $locked */
            $locked = HumiqEmployeeLink::query()->whereKey($link->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->last_event_at !== null && $occurredAt->lt($locked->last_event_at)) {
                return false;
            }

            $before = ['joining_status' => $locked->joining_status->value, 'joined_on' => $locked->joined_on?->toDateString(), 'expected_joining_date' => $locked->expected_joining_date?->toDateString()];
            $locked->update([...$changes, 'last_event_type' => $type, 'last_event_at' => $occurredAt]);
            $link->setRawAttributes($locked->getAttributes(), true);

            $candidate = Candidate::query()->withTrashed()->find($locked->candidate_id);

            if ($candidate !== null) {
                AuditLog::record($candidate, $auditAction, $before, ['employee_code' => $locked->humiq_employee_code, 'joining_status' => $locked->joining_status->value, 'joined_on' => $locked->joined_on?->toDateString(), 'expected_joining_date' => $locked->expected_joining_date?->toDateString()]);
            }

            return true;
        });
    }

    /**
     * The candidate's pending (or joined) joining for the hire HumIQ knows.
     */
    private function joiningFor(HumiqEmployeeLink $link): ?CandidateJoining
    {
        $query = CandidateJoining::query()->latest('id');

        return $link->candidate_application_id !== null
            ? $query->where('candidate_application_id', $link->candidate_application_id)->first()
            : $query->whereHas('candidateApplication', fn ($applications) => $applications->where('candidate_id', $link->candidate_id))->first();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function requireLink(IntegrationConnection $connection, array $data): HumiqEmployeeLink
    {
        [$employeeId, $code] = $this->employee($data, requireBoth: false);

        return $this->linkFor($connection, $employeeId, $code)
            ?? throw new InvalidPayload('Not an employee RMS handed over (no linked candidate).');
    }

    private function linkFor(IntegrationConnection $connection, ?string $employeeId, ?string $code): ?HumiqEmployeeLink
    {
        if ($employeeId === null && $code === null) {
            return null;
        }

        return HumiqEmployeeLink::query()->where('integration_connection_id', $connection->id)
            ->where(fn ($query) => $query->when($employeeId !== null, fn ($q) => $q->orWhere('humiq_employee_id', $employeeId))->when($code !== null, fn ($q) => $q->orWhere('humiq_employee_code', $code)))
            ->first();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: string|null, 1: string|null}
     */
    private function employee(array $data, bool $requireBoth = true): array
    {
        $employeeId = self::text($data['employee_id'] ?? null);
        $code = self::text($data['employee_code'] ?? null);

        if ($requireBoth ? ($employeeId === null || $code === null) : ($employeeId === null && $code === null)) {
            throw new InvalidPayload('The event carries no HumIQ employee id or employee code.');
        }

        return [$employeeId, $code];
    }

    /**
     * The RMS candidate (and application and offer) behind a HumIQ hand-over, from the RMS references
     * HumIQ keeps: external_references {candidate, application, offer} or one external_reference
     * (an offer, application or candidate code). Lookups stay in the connection's tenant.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: Candidate|null, 1: CandidateApplication|null, 2: Offer|null}
     */
    private function target(array $data): array
    {
        $references = is_array($data['external_references'] ?? null) ? $data['external_references'] : [];
        $offerCode = self::text($references['offer'] ?? $references['offer_id'] ?? null);
        $applicationCode = self::text($references['application'] ?? $references['application_id'] ?? null);
        $candidateCode = self::text($references['candidate'] ?? $references['candidate_id'] ?? null);
        $single = self::text($data['external_reference'] ?? null);

        $offer = ($offerCode ?? $single) !== null ? Offer::query()->where('offer_code', $offerCode ?? $single)->first() : null;
        $application = $offer?->candidateApplication
            ?? (($applicationCode ?? $single) !== null ? CandidateApplication::query()->where('application_code', $applicationCode ?? $single)->first() : null);
        $candidate = $application?->candidate
            ?? (($candidateCode ?? $single) !== null ? Candidate::query()->where('candidate_code', $candidateCode ?? $single)->first() : null);

        // References that name different hand-overs (one candidate's code with another's offer) link nothing.
        if (($candidateCode !== null && $candidate !== null && $candidate->candidate_code !== $candidateCode)
            || ($applicationCode !== null && $application !== null && $application->application_code !== $applicationCode)) {
            throw new InvalidPayload('The RMS references on this HumIQ employee name different candidates or applications.');
        }

        if ($candidate !== null && $offer === null && $application === null) {
            $offer = Offer::query()->whereHas('candidateApplication', fn ($applications) => $applications->where('candidate_id', $candidate->id))->latest('id')->first();
            $application = $offer?->candidateApplication;
        }

        return [$candidate, $application, $offer];
    }

    /**
     * An employee HumIQ reports for another application of a linked candidate starts a new hire only
     * once the linked one is over — HumIQ reported it joined or not joined, or RMS closed it (offer
     * declined, withdrawn or lapsed; joining joined or closed). While the linked hire is still open, a
     * second HumIQ employee for the same person is refused, never linked over the first.
     */
    private function startsNewHire(HumiqEmployeeLink $link, CandidateApplication $application): bool
    {
        if ($link->candidate_application_id === null || (int) $link->candidate_application_id === (int) $application->id) {
            return false;
        }

        if (in_array($link->joining_status, [HumiqJoiningStatus::Joined, HumiqJoiningStatus::NotJoined], true)) {
            return true;
        }

        return CandidateJoining::query()->where('candidate_application_id', $link->candidate_application_id)
            ->whereNotIn('status', [JoiningStatus::Expected->value, JoiningStatus::Confirmed->value])->exists()
            || ($link->offer_id !== null && Offer::query()->whereKey($link->offer_id)
                ->whereIn('status', [OfferStatus::Rejected->value, OfferStatus::Withdrawn->value, OfferStatus::Expired->value])->exists());
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, 64) : null;
    }

    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}/', $value) !== 1) {
            return null;
        }

        try {
            return Carbon::createFromFormat('!Y-m-d', substr($value, 0, 10));
        } catch (Throwable) {
            return null;
        }
    }

    private static function instant(mixed $value): ?Carbon
    {
        try {
            return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
