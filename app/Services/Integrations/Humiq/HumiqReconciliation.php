<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\ConnectionStatus;
use App\Enums\HumiqHandoverStatus;
use App\Jobs\ReconcileHumiqHandover;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\HumiqEmployeeLink;
use App\Models\HumiqHandover;
use App\Models\IntegrationConnection;
use App\Models\IntegrationDocumentTransfer;
use App\Models\IntegrationOutboxEvent;
use App\Services\Integrations\Connections\HumiqConnection;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads a hand-over back from HumIQ's status endpoint (contract 1.1 §7) and brings RMS's view of it
 * up to date: HumIQ's status, the employee code, whether HumIQ's joining requirements are met (keys
 * only), whether each handed-over document arrived there (HumiqLateDocuments tells who may send it again), and its
 * verdict — a rejected one is marked for a new upload exactly as document.correction_requested would.
 *
 * When: every open hand-over once a day (next_reconcile_at, queued by integrations:sweep), and at once
 * after an acknowledgement RMS could not apply (flagDue()). A hand-over whose person has joined is still read once a day,
 * for the employee code, which HumIQ's HR may change there without a webhook, and for the documents that did not arrive.
 *
 * Trust: the answer is used only from a 200 of the tenant's own HumIQ (HTTPS through the URL guard,
 * pinned, with the connection's API key) that names the application RMS asked about, and only values
 * the contract defines. It updates the hand-over's view and the employee code of the hire's linked
 * HumIQ employee only: RMS's joining record follows HumIQ's signed employee webhooks, never this read.
 */
class HumiqReconciliation
{
    private const array STATUSES = ['pending', 'upcoming', 'joined', 'not_joined', 'closed'];

    /** Joined hand-overs queued by one sweep, so HumIQ's limit of requests a minute is not reached. */
    private const int JOINED_PER_SWEEP = 50;

    private const array DOCUMENT_STATUSES = ['pending', 'verified', 'rejected'];

    private const array TRANSFER_STATUSES = ['queued', 'stored', 'failed', 'refused'];

    public function __construct(
        private readonly HumiqClient $client,
        private readonly HumiqAcknowledgements $acknowledgements,
        private readonly HumiqEmployeeCodes $codes,
        private readonly HumiqLateDocuments $late,
    ) {}

    public static function nextRun(): Carbon
    {
        return now()->addHours(max(1, (int) config('humiq.reconcile.every_hours', 24)))->startOfSecond();
    }

    /**
     * Queues every open hand-over due for a read on the current tenant's switched-on connection, and the joined ones due
     * for their employee code (one that joined before RMS read those has no next read yet: it is due now).
     */
    public static function dispatchDue(int $limit = 200): int
    {
        $connections = IntegrationConnection::query()->where('type', HumiqConnection::KEY)->where('status', ConnectionStatus::Active->value)->select('id');

        $due = HumiqHandover::query()
            ->whereIn('status', HumiqHandoverStatus::openValues())
            ->whereNotNull('next_reconcile_at')->where('next_reconcile_at', '<=', now())
            ->whereIn('integration_connection_id', $connections)
            ->orderBy('next_reconcile_at')->limit($limit)->pluck('id')
            ->concat(HumiqHandover::query()
                ->where('status', HumiqHandoverStatus::Joined->value)
                ->where(fn ($query) => $query->whereNull('next_reconcile_at')->orWhere('next_reconcile_at', '<=', now()))
                ->whereIn('integration_connection_id', $connections)
                ->orderBy('next_reconcile_at')->limit(self::JOINED_PER_SWEEP)->pluck('id'));

        foreach ($due as $id) {
            ReconcileHumiqHandover::dispatch((int) $id);
        }

        return $due->count();
    }

    /**
     * An acknowledgement about this hand-over could not be applied: read it back from HumIQ now
     * (and again at the next sweep if this read is lost).
     */
    public static function flagDue(HumiqHandover $handover): void
    {
        HumiqHandover::query()->whereKey($handover->getKey())->whereIn('status', HumiqHandoverStatus::openValues())
            ->update(['next_reconcile_at' => now(), 'updated_at' => now()]);

        DB::afterCommit(function () use ($handover): void {
            ReconcileHumiqHandover::dispatch((int) $handover->getKey());
        });
    }

    /**
     * A hand-over sent again for a joiner HumIQ already has: HumIQ answers no employee.created for it
     * (only an on-hold or refused acknowledgement when it cannot apply it), so the hand-over is read
     * back shortly after the send instead of showing "Sent to HumIQ" until the daily read. Live
     * rehearsal 2026-12-16 (D2). The sweep reads it if this job is lost.
     */
    public static function readBackAfterResend(IntegrationOutboxEvent $event): void
    {
        $handover = HumiqHandover::query()->where('outbox_event_id', $event->getKey())->whereIn('status', HumiqHandoverStatus::openValues())->first();

        if ($handover === null || ! HumiqEmployeeLink::query()->where('integration_connection_id', $handover->integration_connection_id)
            ->where('candidate_application_id', $handover->candidate_application_id)->exists()) {
            return;
        }

        $at = now()->addSeconds(max(5, (int) config('humiq.reconcile.after_resend_seconds', 30)))->startOfSecond();
        HumiqHandover::query()->whereKey($handover->getKey())->update(['next_reconcile_at' => $at, 'updated_at' => now()]);

        DB::afterCommit(function () use ($handover, $at): void {
            ReconcileHumiqHandover::dispatch((int) $handover->getKey())->delay($at);
        });
    }

    public function reconcile(int $handoverId): string
    {
        /** @var HumiqHandover|null $handover */
        $handover = HumiqHandover::query()->find($handoverId);

        if ($handover === null) {
            return 'missing';
        }

        $hasJoined = $handover->status === HumiqHandoverStatus::Joined;

        if (! $handover->status->isOpen() && ! $hasJoined) {
            $handover->forceFill(['next_reconcile_at' => null])->save();

            return 'closed';
        }

        $connection = IntegrationConnection::query()->find($handover->integration_connection_id);

        if ($connection === null || $connection->type !== HumiqConnection::KEY || $connection->status !== ConnectionStatus::Active) {
            return 'paused';
        }

        $application = (string) CandidateApplication::query()->whereKey($handover->candidate_application_id)->value('application_code');
        $response = $this->client->handoverStatus($connection, $application);
        $data = $response->data;

        $problem = match (true) {
            ! $response->accepted() => 'HumIQ answered '.($response->status ?? 'nothing').' ('.$response->code.').',
            ($data['application_id'] ?? null) !== $application => 'HumIQ answered about another application.',
            ! in_array($data['status'] ?? null, self::STATUSES, true) => 'HumIQ answered an unknown status.',
            default => null,
        };

        if ($problem !== null) {
            $handover->forceFill(['reconcile_error' => mb_substr($problem, 0, 255), 'next_reconcile_at' => now()->addMinutes(max(1, (int) config('humiq.reconcile.retry_minutes', 60)))])->save();
            Log::warning('humiq.reconcile_failed', ['handover_id' => $handover->getKey(), 'status' => $response->status, 'code' => $response->code]);

            return 'failed';
        }

        $employeeCode = self::employeeCode($data);
        $documents = is_array($data['documents'] ?? null) ? $data['documents'] : [];

        if ($hasJoined) {
            $this->arrivals($handover, $documents);
            $handover->forceFill(['humiq_employee_code' => $employeeCode ?? $handover->humiq_employee_code, 'reconciled_at' => now(), 'reconcile_error' => null, 'next_reconcile_at' => self::nextRun()])->save();

            return $this->followEmployeeCode($handover, $employeeCode) ? 'employee code read' : 'failed';
        }

        $outcome = DB::transaction(function () use ($handover, $data, $employeeCode, $documents): string {
            /** @var HumiqHandover $locked */
            $locked = HumiqHandover::query()->whereKey($handover->getKey())->lockForUpdate()->firstOrFail();
            $humiqStatus = (string) $data['status'];
            $status = $this->statusFrom($locked, $humiqStatus, ($data['handover_reference'] ?? null) === $locked->reference);
            $open = $status->isOpen();
            $before = $locked->status;

            $locked->forceFill([
                'status' => $status,
                'humiq_status' => $humiqStatus,
                'humiq_employee_code' => $employeeCode ?? $locked->humiq_employee_code,
                'humiq_readiness' => self::readiness($data['readiness'] ?? null),
                'reconciled_at' => now(),
                'reconcile_error' => null,
                'next_reconcile_at' => $open || $status === HumiqHandoverStatus::Joined ? self::nextRun() : null,
                'closed_at' => $open ? null : ($locked->closed_at ?? now()),
                ...($status === HumiqHandoverStatus::Upcoming && $before !== HumiqHandoverStatus::Upcoming ? ['action_by' => null, 'reasons' => null] : []),
            ])->save();

            $corrections = $this->documents($locked, $documents);
            $this->arrivals($locked, $documents);

            if ($before !== $status) {
                $candidate = Candidate::query()->withTrashed()->find($locked->candidate_id);

                if ($candidate !== null) {
                    AuditLog::record($candidate, 'humiq_handover_reconciled', ['status' => $before->value], ['reference' => $locked->reference, 'status' => $status->value, 'humiq_status' => $humiqStatus]);
                }
            }

            return $corrections > 0 ? 'reconciled, '.$corrections.' correction(s)' : 'reconciled';
        });

        return $this->followEmployeeCode($handover, $employeeCode) ? $outcome : 'failed';
    }

    /**
     * The employee's code in HumIQ's answer; null when HumIQ has no employee for the hand-over.
     *
     * @param  array<string, mixed>  $data
     */
    private static function employeeCode(array $data): ?string
    {
        $code = is_array($data['employee'] ?? null) ? ($data['employee']['employee_code'] ?? null) : null;
        $code = is_scalar($code) ? mb_substr(trim((string) $code), 0, 64) : '';

        return $code !== '' ? $code : null;
    }

    /**
     * Gives the hire's linked HumIQ employee the code HumIQ has now, audited. Only an existing link of this very
     * application: which employee a candidate is stays with HumIQ's signed employee.created. False when another candidate
     * still holds the code in RMS (HumIQ moved it from one person to another): tried again once that one was read too.
     */
    private function followEmployeeCode(HumiqHandover $handover, ?string $code): bool
    {
        if ($code === null) {
            return true;
        }

        $link = HumiqEmployeeLink::query()->where('integration_connection_id', $handover->integration_connection_id)
            ->where('candidate_id', $handover->candidate_id)->where('candidate_application_id', $handover->candidate_application_id)->first();

        if ($link === null) {
            return true;
        }

        try {
            $this->codes->follow($link, $code);
        } catch (DomainException $e) {
            HumiqHandover::query()->whereKey($handover->getKey())->update([
                'reconcile_error' => mb_substr($e->getMessage(), 0, 255),
                'next_reconcile_at' => now()->addMinutes(max(1, (int) config('humiq.reconcile.retry_minutes', 60))), 'updated_at' => now(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * RMS's view from HumIQ's status: over in HumIQ → joined / not joining / closed; an upcoming
     * joiner made from this hand-over → upcoming, unless RMS must still act on its latest send (refused,
     * or on hold for RMS); otherwise RMS keeps what the acknowledgements said.
     */
    private function statusFrom(HumiqHandover $handover, string $humiqStatus, bool $recorded): HumiqHandoverStatus
    {
        return match ($humiqStatus) {
            'joined' => HumiqHandoverStatus::Joined,
            'not_joined' => HumiqHandoverStatus::NotJoined,
            'closed' => HumiqHandoverStatus::Closed,
            'upcoming' => $recorded && ($handover->status === HumiqHandoverStatus::Sent || $handover->status === HumiqHandoverStatus::Upcoming
                || ($handover->status === HumiqHandoverStatus::OnHold && $handover->action_by === 'humiq')) ? HumiqHandoverStatus::Upcoming : $handover->status,
            default => $handover->status,
        };
    }

    /**
     * HumIQ's verdict on each file RMS handed over for this application (transfersOf()); a newly rejected one is
     * marked for a new upload. Returns the corrections applied.
     *
     * @param  array<int, mixed>  $documents
     */
    private function documents(HumiqHandover $handover, array $documents): int
    {
        $corrections = 0;

        foreach ($documents as $document) {
            if (! is_array($document) || ! in_array($document['humiq_status'] ?? null, self::DOCUMENT_STATUSES, true)) {
                continue;
            }

            $transfers = $this->transfersOf($handover, $document);

            if ($transfers->isEmpty()) {
                continue;
            }

            if ($document['humiq_status'] === 'rejected') {
                $correction = is_scalar($document['correction'] ?? null) && trim((string) $document['correction']) !== '' ? mb_substr(trim((string) $document['correction']), 0, 500) : 'HumIQ HR asked for a new copy of this document.';

                if ($transfers->contains(fn (IntegrationDocumentTransfer $transfer): bool => $transfer->correction !== $correction)) {
                    $this->acknowledgements->markForCorrection($transfers, $correction, now());
                    $corrections++;
                }

                continue;
            }

            IntegrationDocumentTransfer::query()->whereKey($transfers->modelKeys())->update(['humiq_status' => $document['humiq_status'], 'updated_at' => now()]);
        }

        return $corrections;
    }

    /**
     * Notes which files HumIQ has and which it could not take, and tells whoever may send them again. No email: HumIQ is
     * read once a day, and the same files are told of once.
     *
     * @param  array<int, mixed>  $documents
     */
    private function arrivals(HumiqHandover $handover, array $documents): void
    {
        foreach ($documents as $document) {
            if (! is_array($document) || ! in_array($document['transfer'] ?? null, self::TRANSFER_STATUSES, true)) {
                continue;
            }

            $arrived = ! in_array($document['transfer'], ['failed', 'refused'], true);
            $problem = is_scalar($document['problem'] ?? null) ? trim((string) $document['problem']) : '';

            IntegrationDocumentTransfer::query()->whereKey($this->transfersOf($handover, $document)->modelKeys())->update([
                'humiq_transfer' => $document['transfer'],
                'humiq_problem' => $arrived || $problem === '' ? null : mb_substr($problem, 0, 300),
                'updated_at' => now(),
            ]);
        }

        rescue(fn () => $this->late->tell($handover, byEmail: false));
    }

    /**
     * The sends of one file HumIQ lists: by RMS's document id, else (sent before documents had ids) by its type and SHA-256,
     * as one scan may be two documents.
     *
     * @param  array<string, mixed>  $document
     * @return Collection<int, IntegrationDocumentTransfer>
     */
    private function transfersOf(HumiqHandover $handover, array $document): Collection
    {
        $id = is_scalar($document['id'] ?? null) ? (string) $document['id'] : null;
        $sha256 = is_string($document['sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/i', $document['sha256']) === 1 ? strtolower($document['sha256']) : null;
        $type = is_string($document['type'] ?? null) ? $document['type'] : null;
        $query = fn (): Builder => IntegrationDocumentTransfer::query()->whereIn('integration_outbox_id', IntegrationOutboxEvent::query()
            ->where('integration_connection_id', $handover->integration_connection_id)
            ->where('candidate_application_id', $handover->candidate_application_id)->select('id'));
        $byId = $id !== null ? $query()->where('document_id', $id)->get() : new Collection;

        return $byId->isNotEmpty() || $sha256 === null ? $byId
            : $query()->where('sha256', $sha256)->when($type !== null, fn (Builder $sends) => $sends->where('document_type', $type))->get();
    }

    /**
     * @return array{ready: bool, requirements: list<array{key: string, met: bool}>}|null
     */
    private static function readiness(mixed $readiness): ?array
    {
        if (! is_array($readiness)) {
            return null;
        }

        $requirements = collect(is_array($readiness['requirements'] ?? null) ? $readiness['requirements'] : [])
            ->filter(fn (mixed $requirement): bool => is_array($requirement) && is_string($requirement['key'] ?? null) && preg_match('/^[a-z_]{1,40}$/', $requirement['key']) === 1)
            ->map(fn (array $requirement): array => ['key' => $requirement['key'], 'met' => ($requirement['met'] ?? false) === true])
            ->values()->all();

        return ['ready' => ($readiness['ready'] ?? false) === true, 'requirements' => $requirements];
    }

    /**
     * Never lets one hand-over's failure stop the others (used by the job).
     */
    public function reconcileSafely(int $handoverId): string
    {
        try {
            return $this->reconcile($handoverId);
        } catch (Throwable $e) {
            report($e);
            HumiqHandover::query()->whereKey($handoverId)->update(['reconcile_error' => 'Reconciliation failed ('.class_basename($e).').', 'next_reconcile_at' => now()->addMinutes(max(1, (int) config('humiq.reconcile.retry_minutes', 60))), 'updated_at' => now()]);

            return 'error';
        }
    }
}
