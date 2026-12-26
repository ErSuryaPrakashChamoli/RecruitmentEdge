<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\DocumentStatus;
use App\Enums\HumiqHandoverStatus;
use App\Enums\HumiqJoiningStatus;
use App\Enums\IntegrationOutboxStatus;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\CandidateJoining;
use App\Models\HumiqEmployeeLink;
use App\Models\HumiqHandover;
use App\Models\IntegrationConnection;
use App\Models\IntegrationOutboxEvent;
use App\Models\Offer;
use App\Models\Shift;
use App\Models\User;
use App\Services\CandidateOnboardingService;
use App\Services\HierarchyService;
use App\Services\JoiningVerificationService;
use App\Services\Lifecycle\RowLock;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferService;
use App\Services\OnboardingSections;
use App\Services\SequenceCodeGenerator;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * RMS's formal hand-over of an accepted offer to HumIQ (contract 1.1 §3–4): an authorised user
 * approves it on the joining record once RMS's own steps are complete, and RMS sends
 * candidate.handed_over with `handover` {reference, handed_over_at, preboarding_completed_at}.
 *
 * Who may approve: a member holding joining.confirm and offers.release (the authority that releases
 * offers) with the application in their team (HierarchyService). Who approved stays in RMS (the hand-
 * over row and the audit trail); HumIQ hears only the reference and the times.
 *
 * Checks (contract §3), re-read under the application's lock:
 * - the joining's offer is this application's accepted offer, with the yearly CTC HumIQ works out the
 *   salary breakup from;
 * - the person was marked as joined in RMS (owner, 2026-12-26: the hand-over is the last step). Someone handed over
 *   before that rule can be sent again while they are still to join;
 * - the joining documents are verified (default) or, as the connection's hand-over settings say, not
 *   required;
 * - a recruiter verified the candidate's details (JoiningVerificationService; owner, 2026-12-21);
 * - for someone still to join, an expected joining date that is not past. HumIQ parks a past date for its HR, also the
 *   one a person joined on: the approver is told (datePassed());
 * - HumIQ has not reported this hire joined or not joining, the hand-over is still open in HumIQ,
 *   and no earlier send of it is still on its way or failed.
 * - once HumIQ has given its lists (contract 1.2): the company, place, department, designation and
 *   employment type stand for HumIQ records, and one salary structure applies (HumiqPlacement) — so
 *   HumIQ works the salary out from the CTC with exactly what RMS approved. The approver may settle
 *   these in the hand-over itself ($choices);
 * - everything HR needs to onboard the person is there (contract 1.3): the candidate's details and
 *   documents (OnboardingSections) and the employment details (grade, employee category, shift,
 *   reporting manager …), as the connection's settings and HumIQ itself ask (required()).
 * Without the lists the company is not checked in RMS: RMS sends its organisation's legal name, and
 * a refusal comes back as handover.rejected.
 *
 * One hand-over per application per connection, reference HO-<year>-<n>. Sending it again after
 * HumIQ put it on hold or refused it (or after a change) keeps the reference, records a new event
 * (new event id) and a new approval.
 */
class HumiqHandovers
{
    public const string DOCUMENTS_NONE = 'none';

    public const string DOCUMENTS_VERIFIED = 'verified';

    public const string MANAGER = 'reporting_manager';

    /** What a hand-over waits for unless the connection's settings say otherwise. */
    private const array DETAILS = ['personal', 'address', 'family', 'emergency_contact', 'education', 'previous_employment', 'statutory', OnboardingSections::DOCUMENTS, self::MANAGER, 'shift', 'grade', 'employee_category'];

    public function __construct(
        private readonly HumiqOutbox $outbox,
        private readonly HierarchyService $hierarchy,
        private readonly SequenceCodeGenerator $codes,
        private readonly HumiqCatalogues $catalogues,
        private readonly OfferService $offers,
        private readonly CandidateOnboardingService $onboarding,
        private readonly JoiningVerificationService $verification,
    ) {}

    /**
     * The connection's hand-over checks (Administration → HumIQ HRMS → Edit settings), with defaults.
     *
     * @return array{documents: string, details: list<string>}
     */
    public static function checks(?IntegrationConnection $connection): array
    {
        $config = (array) ($connection?->config ?? []);
        $documents = $config['handover_documents'] ?? null;

        return [
            // "Submitted" was a choice until 2026-12-21; every hand-over waits for the check now.
            'documents' => $documents === self::DOCUMENTS_NONE ? self::DOCUMENTS_NONE : self::DOCUMENTS_VERIFIED,
            'details' => is_array($config['handover_details'] ?? null)
                ? array_values(array_intersect(array_keys(self::detailOptions()), $config['handover_details']))
                : self::DETAILS,
        ];
    }

    /**
     * The details a hand-over can be made to wait for: the candidate's, then those of their employment.
     *
     * @return array<string, string>
     */
    public static function detailOptions(): array
    {
        return [...OnboardingSections::labels(), self::MANAGER => 'Reporting manager', 'shift' => 'Shift', 'grade' => 'Grade', 'level' => 'Level', ...HumiqLists::ON_JOINING];
    }

    /**
     * What a hand-over waits for: what the connection's settings ask, and what HumIQ itself does. Documents are left out
     * when the settings need none.
     *
     * @return list<string>
     */
    public function required(?IntegrationConnection $connection = null): array
    {
        $checks = self::checks($connection ?? HumiqConnectionService::current());
        $lists = $this->catalogues->lists();

        return collect([...$checks['details'], ...($lists?->requiredSections() ?? []), ...($lists?->requiredPosition() ?? [])])->unique()
            ->reject(fn (string $detail): bool => $detail === OnboardingSections::DOCUMENTS && $checks['documents'] === self::DOCUMENTS_NONE)
            ->values()->all();
    }

    public static function needsDocuments(): bool
    {
        return self::checks(HumiqConnectionService::current())['documents'] !== self::DOCUMENTS_NONE;
    }

    /**
     * @return array<string, string>
     */
    public static function documentOptions(): array
    {
        return [
            self::DOCUMENTS_VERIFIED => 'Verified',
            self::DOCUMENTS_NONE => 'Not required',
        ];
    }

    public static function forJoining(CandidateJoining $joining): ?HumiqHandover
    {
        $connection = HumiqConnectionService::current();

        return $connection === null ? null : HumiqHandover::query()->where('integration_connection_id', $connection->id)
            ->where('candidate_application_id', $joining->candidate_application_id)->first();
    }

    public function mayApprove(User $actor, CandidateJoining $joining): bool
    {
        return $actor->can('joining.confirm') && $actor->can('offers.release')
            && $this->hierarchy->canView($actor, $joining->candidateApplication?->recruiter);
    }

    /**
     * The hire in HumIQ's terms, or null when HumIQ has not given its lists or there is no offer.
     */
    public function placement(CandidateJoining $joining): ?HumiqPlacement
    {
        $lists = $this->catalogues->lists();
        $offer = $joining->offer_id !== null ? Offer::query()->find($joining->offer_id) : null;

        return $lists !== null && $offer !== null ? HumiqPlacement::of($offer, $lists, $joining->dateForHumiq(), $joining) : null;
    }

    /**
     * What keeps the joining from being handed over now, HumIQ's choices (placement()) apart; empty when it is ready.
     *
     * @return list<string>
     */
    public function problems(CandidateJoining $joining, ?IntegrationConnection $connection = null): array
    {
        $connection ??= HumiqConnectionService::current();

        if ($connection === null) {
            return ['Set up the HumIQ connection first (Administration → HumIQ HRMS).'];
        }

        $problems = [];
        $offer = $joining->offer_id !== null ? Offer::query()->find($joining->offer_id) : null;

        if ($offer === null || $offer->status !== OfferStatus::Accepted || (int) $offer->candidate_application_id !== (int) $joining->candidate_application_id) {
            $problems[] = 'The offer is not accepted (or it was withdrawn, declined or lapsed).';
        } elseif ((float) $offer->offered_ctc <= 0) {
            $problems[] = 'The offer has no CTC: HumIQ works out the salary from it.';
        }

        $handover = HumiqHandover::query()->where('integration_connection_id', $connection->id)
            ->where('candidate_application_id', $joining->candidate_application_id)->first();

        if ($joining->isToCome() && $handover === null) {
            $problems[] = 'The candidate is not marked as joined yet: the hand-over comes after that.';
        } elseif ($joining->isToCome()) {
            if ($joining->expected_doj === null) {
                $problems[] = 'Set the expected joining date.';
            } elseif ($joining->expected_doj->toDateString() < MetricPeriod::now()->toDateString()) {
                $problems[] = 'The expected joining date has passed: set a date to come.';
            }
        } elseif ($joining->status !== JoiningStatus::Joined) {
            $problems[] = "The joining is {$joining->status->label()}.";
        }

        $problems = [...$problems, ...$this->missingDetails($joining, $connection), ...$this->unverified($joining, $connection)];

        $settled = HumiqEmployeeLink::query()->where('integration_connection_id', $connection->id)
            ->where('candidate_application_id', $joining->candidate_application_id)->first()?->joining_status;

        if (in_array($settled, [HumiqJoiningStatus::Joined, HumiqJoiningStatus::NotJoined], true)) {
            $problems[] = "HumIQ reports this hire as {$settled->label()}.";
        }

        if ($handover !== null && ! $handover->status->isOpen()) {
            $problems[] = "The hand-over {$handover->reference} is closed in HumIQ ({$handover->status->label()}).";
        }

        // Eloquent's value() gives the cast status (an enum), not the stored string.
        $lastSend = $handover?->outbox_event_id !== null ? IntegrationOutboxEvent::query()->whereKey($handover->outbox_event_id)->value('status') : null;

        if (in_array($lastSend, [IntegrationOutboxStatus::Pending, IntegrationOutboxStatus::Processing, IntegrationOutboxStatus::Retrying], true)) {
            $problems[] = "The hand-over {$handover->reference} is still being sent to HumIQ.";
        } elseif ($lastSend === IntegrationOutboxStatus::Failed) {
            $problems[] = "The last send of {$handover->reference} did not reach HumIQ: retry or dismiss it on the HumIQ HRMS page first.";
        }

        return $problems;
    }

    /**
     * The person joined on a day that is over: HumIQ then asks its HR for a date before it creates the employee.
     */
    public static function datePassed(CandidateJoining $joining): bool
    {
        return $joining->status === JoiningStatus::Joined && $joining->dateForHumiq() < MetricPeriod::now()->toDateString();
    }

    /**
     * What HR needs to onboard this person and nobody has filled in yet, one line each; what is chosen from HumIQ's
     * lists apart (HumiqPlacement::missing()).
     *
     * @return list<string>
     */
    public function missingDetails(CandidateJoining $joining, ?IntegrationConnection $connection = null): array
    {
        $required = $this->required($connection);
        $candidate = $joining->candidateApplication?->candidate()->withTrashed()->first();
        $lines = $candidate !== null ? OnboardingSections::lines($this->onboarding->missing($candidate, $required)) : [];

        if (in_array(self::MANAGER, $required, true) && $joining->managerOnJoining() === null) {
            $lines[] = 'Choose the reporting manager.';
        }

        // An organisation that keeps no shifts has none to choose.
        if (in_array('shift', $required, true) && $joining->workingShift() === null && Shift::query()->where('is_active', true)->exists()) {
            $lines[] = 'Choose the shift.';
        }

        return $lines;
    }

    /**
     * What the candidate sent in and no recruiter has checked yet, one line each. Details that are not complete are not
     * asked to be verified as well.
     *
     * @return list<string>
     */
    public function unverified(CandidateJoining $joining, ?IntegrationConnection $connection = null): array
    {
        $candidate = $joining->candidateApplication?->candidate()->withTrashed()->first();

        if ($candidate === null) {
            return [];
        }

        $details = array_values(array_diff(array_intersect(array_keys(OnboardingSections::LABELS), $this->required($connection)), [OnboardingSections::DOCUMENTS]));
        $areUnverified = $details !== [] && $this->onboarding->missing($candidate, $details) === [] && $this->onboarding->of($candidate)->details_verified_at === null;

        return array_values(array_filter([
            self::checks($connection ?? HumiqConnectionService::current())['documents'] === self::DOCUMENTS_VERIFIED ? $this->verification->documentProblem($joining, $candidate) : null,
            $areUnverified ? "The candidate's details are not verified yet." : null,
        ]));
    }

    /**
     * Keeps the employment details of this hire before it is handed over, or changes them after: HumIQ then hears of
     * them as a revision of the offer.
     *
     * @param  array<string, mixed>  $details  any of Offer::HUMIQ, `matches`, `humiq_position`, `shift_id`, `reporting_manager_id`
     *
     * @throws DomainException when the actor may not, or the joining is over
     */
    public function saveEmployment(CandidateJoining $joining, User $actor, array $details): void
    {
        if (! $actor->can('update', $joining)) {
            throw new DomainException('You cannot change this joining.');
        }

        try {
            DB::transaction(function () use ($joining, $details): void {
                RowLock::key(CandidateApplication::class, (int) $joining->candidate_application_id);
                RowLock::fresh($joining);

                if (! $joining->isToCome() && ! $joining->awaitsHumiq()) {
                    throw new DomainException("The joining is {$joining->status->label()}: its employment details no longer change here.");
                }

                $before = $this->employmentNow($joining);
                $this->settle($joining, $details);
                $offer = $joining->offer_id !== null ? Offer::query()->find($joining->offer_id) : null;
                $handedOver = HumiqHandover::query()->where('candidate_application_id', $joining->candidate_application_id)->exists();

                if ($offer !== null && $handedOver && $this->employmentNow($joining) !== $before) {
                    $this->outbox->offerRevised($offer);
                }
            });
        } catch (Throwable $e) {
            $this->catalogues->forget();

            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function employmentNow(CandidateJoining $joining): array
    {
        return ['shift' => $joining->shift_id, 'manager' => $joining->reporting_manager_id, 'codes' => $this->placement($joining)?->positionCodes()];
    }

    /**
     * Approves and sends the hand-over (the approval is the authorised user's action itself).
     *
     * @param  array<string, mixed>  $choices  what the approver settled with it: any of Offer::HUMIQ, and `matches` (list => HumIQ code) for RMS values HumIQ did not know
     *
     * @throws DomainException when the actor may not, or RMS's steps are not complete
     */
    public function handOver(CandidateJoining $joining, User $actor, array $choices = []): HumiqHandover
    {
        if (! $this->mayApprove($actor, $joining)) {
            throw new DomainException('Handing a candidate over to HumIQ needs the joining.confirm and offers.release permissions, with the candidate in your team.');
        }

        $connection = HumiqConnectionService::current() ?? throw new DomainException('Set up the HumIQ connection first (Administration → HumIQ HRMS).');

        try {
            return DB::transaction(fn (): HumiqHandover => $this->approve($joining, $actor, $connection, $choices));
        } catch (Throwable $e) {
            // Matches made in this hand-over went with it.
            $this->catalogues->forget();

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $choices
     */
    private function approve(CandidateJoining $joining, User $actor, IntegrationConnection $connection, array $choices): HumiqHandover
    {
        RowLock::key(CandidateApplication::class, (int) $joining->candidate_application_id);
        RowLock::fresh($joining);
        $this->settle($joining, $choices);

        $placement = $this->placement($joining);
        $problems = [...$this->problems($joining, $connection), ...($placement?->problems($this->required($connection)) ?? [])];

        if ($problems !== []) {
            throw new DomainException('Not ready for HumIQ: '.implode(' ', $problems));
        }

        /** @var Offer $offer */
        $offer = Offer::query()->findOrFail($joining->offer_id);

        if ($placement !== null) {
            $this->keepOnOffer($offer, $placement->offerColumns());
        }

        /** @var CandidateApplication $application */
        $application = CandidateApplication::query()->findOrFail($joining->candidate_application_id);
        /** @var HumiqHandover|null $handover */
        $handover = HumiqHandover::query()->where('integration_connection_id', $connection->id)
            ->where('candidate_application_id', $application->id)->lockForUpdate()->first();
        $before = $handover !== null ? ['status' => $handover->status->value, 'offer_id' => $handover->offer_id, 'times_sent' => $handover->times_sent] : null;

        $attributes = [
            'offer_id' => $offer->id,
            'candidate_joining_id' => $joining->id,
            'status' => HumiqHandoverStatus::Sent,
            'action_by' => null,
            'reasons' => null,
            'handed_over_at' => now()->startOfSecond(),
            'preboarding_completed_at' => self::preboardingCompletedAt($joining),
            'approved_by' => $actor->getKey(),
            'next_reconcile_at' => HumiqReconciliation::nextRun(),
            'reconcile_error' => null,
        ];

        if ($handover === null) {
            $handover = HumiqHandover::query()->create([
                ...$attributes,
                'integration_connection_id' => $connection->id,
                'reference' => $this->codes->next('HO'),
                'candidate_id' => $application->candidate_id,
                'candidate_application_id' => $application->id,
                'times_sent' => 1,
            ]);
        } else {
            $handover->forceFill([...$attributes, 'times_sent' => (int) $handover->times_sent + 1])->save();
        }

        $event = $this->outbox->handedOver($connection, $handover, $offer, $joining);
        $handover->forceFill(['outbox_event_id' => $event->id])->save();

        /** @var Candidate $candidate */
        $candidate = Candidate::query()->withTrashed()->findOrFail($application->candidate_id);
        AuditLog::record($candidate, 'humiq_handover_approved', $before, [
            'reference' => $handover->reference,
            'application' => $application->application_code,
            'offer' => $offer->offer_code,
            'event_id' => $event->event_id,
            'approved_by_user_id' => $actor->getKey(),
            'preboarding_completed_at' => $handover->preboarding_completed_at?->toIso8601String(),
            'times_sent' => $handover->times_sent,
            ...($placement !== null ? ['humiq_codes' => array_filter([...$placement->positionCodes(), 'salary_structure' => $placement->structure])] : []),
        ]);

        return $handover;
    }

    /**
     * Keeps what was chosen for this hire: the codes on the offer and the joining, the matches for every later hire.
     *
     * @param  array<string, mixed>  $choices
     */
    private function settle(CandidateJoining $joining, array $choices): void
    {
        $offer = $joining->offer_id !== null ? Offer::query()->find($joining->offer_id) : null;
        $lists = $this->catalogues->lists();
        $joining->fill(array_intersect_key($choices, ['shift_id' => true, 'reporting_manager_id' => true]));

        if (is_array($choices['humiq_position'] ?? null) && $lists !== null) {
            $chosen = array_filter(array_intersect_key($choices['humiq_position'], HumiqLists::ON_JOINING), filled(...));

            foreach ($chosen as $list => $code) {
                if ($lists->entry($list, (string) $code) === null) {
                    throw new DomainException('HumIQ does not offer the '.strtolower(HumiqLists::LABELS[$list])." {$code}: choose one from its lists.");
                }
            }

            $joining->humiq_position = $chosen !== [] ? array_map(strval(...), $chosen) : null;
        }

        $joining->save();
        $joining->unsetRelations();

        if ($choices === [] || $offer === null || $lists === null) {
            return;
        }

        // The company first: which values HumIQ does not know depends on it.
        $this->keepOnOffer($offer, array_intersect_key($choices, Offer::HUMIQ));
        $unmatched = $this->placement($joining)->unmatched ?? [];

        foreach (array_intersect_key((array) ($choices['matches'] ?? []), $unmatched) as $list => $code) {
            if (filled($code)) {
                $this->catalogues->link($list, $unmatched[$list]['value'], (string) $code);
            }
        }
    }

    /**
     * Part of the hand-over that carries them, so not a change HumIQ hears of separately.
     *
     * @param  array<string, string|null>  $columns
     */
    private function keepOnOffer(Offer $offer, array $columns): void
    {
        HumiqOutbox::withoutRecording(fn (): Offer => $this->offers->updateTerms($offer, $columns));
    }

    /**
     * When RMS's own preboarding was complete: the latest of the candidate's joining confirmation, their submitted joining
     * details, and the verification of those details and of the joining's documents, as RMS recorded them. Null when RMS
     * has none of them.
     */
    public static function preboardingCompletedAt(CandidateJoining $joining): ?Carbon
    {
        $verified = CandidateDocument::query()->where('candidate_joining_id', $joining->id)
            ->where('status', DocumentStatus::Verified->value)->max('verified_at');

        $detail = $joining->candidateApplication?->candidate()->withTrashed()->first()?->onboardingDetail;
        $latest = collect([$joining->confirmed_at, $verified !== null ? Carbon::parse($verified) : null, $detail?->submitted_at, $detail?->details_verified_at])->filter()->max();

        return $latest !== null ? Carbon::parse($latest)->startOfSecond() : null;
    }
}
