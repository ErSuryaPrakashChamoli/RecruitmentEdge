<?php

namespace App\Services;

use App\Enums\DocumentCategory;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\JoiningStatus;
use App\Enums\TimelineEventType;
use App\Enums\TimelineSource;
use App\Enums\TimelineVisibility;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Mail\CandidatePreboardingLink;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateDocument;
use App\Models\CandidateJoining;
use App\Models\CandidateOnboardingDetail;
use App\Models\CandidatePortalAccount;
use App\Models\Employee;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\Integrations\Humiq\HumiqOutbox;
use App\Services\Metrics\MetricPeriod;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Preboarding: a selected candidate's details for the HR system (OnboardingSections), asked from the candidate through
 * their portal and completed by the recruiter, before RMS hands the hire over to HumIQ.
 *
 * - request() emails the candidate the link and opens the form; asked again, it reopens a submitted one. The first time
 *   is by itself, once the offer is accepted (App\Listeners\AskForJoiningDetails);
 * - remind() emails them again while they have not submitted;
 * - somebody who has joined can still be asked while HumIQ has their hand-over open and sends something back;
 * - save() keeps any section, half finished or not: what is written must be well formed, nothing has to be there;
 * - noteWhetherAllIn() marks the moment nothing is missing any more: from then on the recruiter can check;
 * - submit() is the candidate's "this is all": only once nothing is missing. The form is then closed to them;
 * - markVerified() is the recruiter's "this is right" (JoiningVerificationService). Whatever changes later undoes it.
 *
 * Who filled what is audited by section, never by value. A change after the hand-over goes to HumIQ (HumiqOutbox).
 */
class CandidateOnboardingService
{
    /** Days between two reminders, and between them for somebody who joins within SOON_DAYS. */
    public const int REMIND_EVERY_DAYS = 7;

    public const int REMIND_SOON_EVERY_DAYS = 3;

    public const int SOON_DAYS = 21;

    public function __construct(
        private readonly CandidatePortalService $portal,
        private readonly CandidateTimelineService $timeline,
        private readonly NotificationDispatchService $notifications,
        private readonly HumiqOutbox $outbox,
    ) {}

    /**
     * The candidate's details, or an empty record (not saved yet).
     */
    public function of(Candidate $candidate): CandidateOnboardingDetail
    {
        return CandidateOnboardingDetail::query()->firstOrNew(['candidate_id' => $candidate->id]);
    }

    /**
     * The joining the details are for, while the person is still to join.
     */
    public function openJoining(int $candidateId): ?CandidateJoining
    {
        return CandidateJoining::query()->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed])
            ->whereHas('candidateApplication', fn ($application) => $application->where('candidate_id', $candidateId))->latest('id')->first();
    }

    /**
     * The joining the candidate can still be asked about: the one to come, or one whose hand-over is open in HumIQ.
     */
    public function askableJoining(int $candidateId): ?CandidateJoining
    {
        return $this->openJoining($candidateId) ?? CandidateJoining::query()->where('status', JoiningStatus::Joined)
            ->whereHas('candidateApplication', fn ($application) => $application->where('candidate_id', $candidateId))
            ->latest('id')->get()->first(fn (CandidateJoining $joining): bool => $joining->mayAskCandidate());
    }

    /**
     * Whether the candidate was asked for their details and can still change them.
     */
    public function isOpenFor(CandidatePortalAccount $account): bool
    {
        $detail = CandidateOnboardingDetail::query()->where('candidate_id', $account->candidate_id)->first();

        return $detail?->requested_at !== null && $detail->submitted_at === null && $this->askableJoining((int) $account->candidate_id) !== null;
    }

    /**
     * Emails the candidate the preboarding link: to set a password first if they have none. The link is never shown to
     * staff (CandidatePortalService::invite()). The email names what they still have to correct.
     *
     * @param  Employee|null  $actor  null when RMS asks by itself
     * @param  string|null  $note  what to correct in the details, in words the candidate reads
     *
     * @throws DomainException when the person is no longer to join, or has no usable email address
     */
    public function request(CandidateJoining $joining, ?Employee $actor, ?string $note = null): void
    {
        if (! $joining->mayAskCandidate()) {
            throw new DomainException("The joining is {$joining->status->label()}: there is nothing left to ask the candidate.");
        }

        $candidate = $joining->candidateApplication->candidate;

        $account = DB::transaction(function () use ($candidate, $actor, $note): CandidatePortalAccount {
            $account = $this->portal->grantAccess($candidate, $actor);
            $detail = $this->locked($candidate);
            $again = $detail->requested_at !== null;
            $detail->fill([
                'requested_at' => now(), 'requested_by' => $actor?->id, 'reminded_at' => null, 'submitted_at' => null, 'all_in_at' => null,
                // An earlier note stands until the candidate submits again.
                ...(filled($note) ? ['correction_note' => trim($note), 'details_verified_at' => null, 'details_verified_by' => null] : []),
            ])->save();

            AuditLog::record($candidate, $again ? 'preboarding_requested_again' : 'preboarding_requested', null, ['email' => $account->email]);
            $this->timeline->record($candidate, TimelineEventType::PortalAccess, $again ? 'Asked again for the joining details' : 'Asked for the joining details',
                source: $actor !== null ? TimelineSource::Recruiter : TimelineSource::System, actor: $actor);

            return $account;
        });

        $this->mailLink($joining, $candidate, $account);
    }

    /**
     * Emails the link once more to a candidate who has not submitted, when it is time to (joinings:remind-details). Taken
     * first, so that two runs never send it twice.
     *
     * @return bool whether the candidate was reminded
     */
    public function remind(CandidateJoining $joining): bool
    {
        $candidate = $joining->candidateApplication?->candidate;
        $detail = $candidate?->onboardingDetail;

        if ($detail === null || ! $this->isReminderDue($joining, $detail)) {
            return false;
        }

        // Access that staff took away stays away.
        $account = CandidatePortalAccount::query()->where('candidate_id', $candidate->id)->where('is_active', true)->first();

        if ($account === null) {
            return false;
        }

        $isTaken = CandidateOnboardingDetail::query()->whereKey($detail->id)->whereNull('submitted_at')
            ->where('requested_at', $detail->requested_at)->where('reminded_at', $detail->reminded_at)
            ->update(['reminded_at' => now()]) === 0;

        if ($isTaken) {
            return false;
        }

        $this->mailLink($joining, $candidate, $account, isReminder: true);
        AuditLog::record($candidate, 'preboarding_reminded', null, ['email' => $account->email]);

        return true;
    }

    /**
     * Counted in days of the business calendar since the candidate last heard from us: closer together shortly before
     * they join, and no more once the joining date has passed.
     */
    private function isReminderDue(CandidateJoining $joining, CandidateOnboardingDetail $detail): bool
    {
        if (! $joining->isToCome() || $detail->requested_at === null || $detail->submitted_at !== null) {
            return false;
        }

        $today = MetricPeriod::now()->toDateString();
        $joinsOn = $joining->expected_doj?->toDateString();
        $gap = $joinsOn !== null && $joinsOn <= MetricPeriod::now()->addDays(self::SOON_DAYS)->toDateString() ? self::REMIND_SOON_EVERY_DAYS : self::REMIND_EVERY_DAYS;
        $lastHeard = MetricPeriod::businessDate(max($detail->requested_at, $detail->reminded_at ?? $detail->requested_at));

        return ($joinsOn === null || $joinsOn >= $today) && $lastHeard <= MetricPeriod::now()->subDays($gap)->toDateString();
    }

    private function mailLink(CandidateJoining $joining, Candidate $candidate, CandidatePortalAccount $account, bool $isReminder = false): void
    {
        $hasPassword = filled($account->getRawOriginal('password'));

        $mail = new CandidatePreboardingLink(
            $candidate->full_name,
            $hasPassword ? route('portal.preboarding.show') : $this->portal->passwordLink($account),
            $hasPassword,
            $joining->expected_doj?->format('j F Y'),
            $this->corrections($candidate),
            $isReminder,
        );
        $mail->hasJoined = $joining->status === JoiningStatus::Joined;

        Mail::to($account->email)->send($mail);
    }

    /**
     * What the recruiter asked the candidate to put right and they have not yet: the note on their details, and each
     * refused document without a newer copy. A new copy answers one request of its kind, the oldest first.
     *
     * @return list<string>
     */
    public function corrections(Candidate $candidate): array
    {
        $documents = $this->documentsOf($candidate);
        $used = [];

        $refused = $documents
            ->filter(fn (CandidateDocument $document): bool => $document->status === DocumentStatus::Rejected && filled($document->rejection_reason))
            ->reject(function (CandidateDocument $document) use ($documents, &$used): bool {
                $copy = $documents->first(fn (CandidateDocument $newer): bool => ! in_array($newer->id, $used, true) && self::replaces($newer, $document));

                if ($copy !== null) {
                    $used[] = $copy->id;
                }

                return $copy !== null;
            })
            ->map(fn (CandidateDocument $document): string => "{$document->document_type->label()}: {$document->rejection_reason}");

        return array_values(array_filter([$this->of($candidate)->correction_note, ...$refused->values()->all()]));
    }

    /**
     * The kinds of document that were sent back and of which nothing new came. One file may answer several requests of its
     * kind (two mark sheets in one PDF): whether it does is for the recruiter to see.
     *
     * @return list<DocumentType>
     */
    public function awaitedCopies(Candidate $candidate): array
    {
        $documents = $this->documentsOf($candidate);

        return $documents
            ->filter(fn (CandidateDocument $document): bool => $document->status === DocumentStatus::Rejected && $document->sent_back_at !== null
                && ! $documents->contains(fn (CandidateDocument $newer): bool => self::replaces($newer, $document)))
            ->map(fn (CandidateDocument $document): DocumentType => $document->document_type)
            ->unique()->values()->all();
    }

    /**
     * @param  list<DocumentType>  $awaited
     */
    public static function awaitedLine(array $awaited): string
    {
        return 'Waiting for a new copy: '.implode(', ', array_map(fn (DocumentType $type): string => $type->label(), $awaited)).'.';
    }

    /**
     * Whether $newer came in the place of $refused: after it was sent back, and of the same kind, because the candidate's
     * form has one place for each kind (a new Photo ID comes in as ID Proof).
     */
    private static function replaces(CandidateDocument $newer, CandidateDocument $refused): bool
    {
        return $newer->id > $refused->id
            && $newer->status !== DocumentStatus::Rejected
            && $newer->sorted_at === null
            && $newer->document_type->category() === $refused->document_type->category()
            && ($refused->sent_back_at === null || $newer->created_at >= $refused->sent_back_at);
    }

    /**
     * @return Collection<int, CandidateDocument>
     */
    private function documentsOf(Candidate $candidate): Collection
    {
        return CandidateDocument::query()->where('candidate_id', $candidate->id)->orderBy('id')->get()->toBase();
    }

    /**
     * What an earlier joining of this person asked for and verified does not count for a new one.
     */
    public function startAgain(int $candidateId): void
    {
        CandidateOnboardingDetail::query()->where('candidate_id', $candidateId)->update([
            'requested_at' => null, 'requested_by' => null, 'reminded_at' => null, 'submitted_at' => null, 'all_in_at' => null,
            'correction_note' => null, 'details_verified_at' => null, 'details_verified_by' => null,
        ]);
    }

    /**
     * The recruiter's check of the details (JoiningVerificationService::verifyDetails()).
     *
     * @throws DomainException naming what is missing
     */
    public function markVerified(Candidate $candidate, ?Employee $actor): void
    {
        DB::transaction(function () use ($candidate, $actor): void {
            $detail = $this->locked($candidate);
            $missing = $this->missing($candidate, array_values(array_diff($this->requiredSections(), [OnboardingSections::DOCUMENTS])));

            if ($missing !== [] || ! $detail->exists) {
                throw new DomainException($missing !== [] ? 'Still needed — '.implode(' ', OnboardingSections::lines($missing)) : 'There are no details to verify yet.');
            }

            $detail->fill(['details_verified_at' => now(), 'details_verified_by' => $actor?->id])->save();
            AuditLog::record($candidate, 'onboarding_details_verified', null, ['verified_at' => $detail->details_verified_at->toIso8601String()]);
        });
    }

    /**
     * Keeps the given sections, leaving the others as they are.
     *
     * @param  array<string, mixed>  $details  section => its fields or rows (and is_fresher)
     * @param  CandidatePortalAccount|null  $by  the candidate, when they fill it themselves; null: staff
     * @return list<string> the sections that changed
     *
     * @throws ValidationException naming the field that is not well formed
     * @throws DomainException when the candidate may not change them (any more)
     */
    public function save(Candidate $candidate, array $details, ?CandidatePortalAccount $by = null): array
    {
        $sections = array_values(array_intersect(array_keys(OnboardingSections::LABELS), array_keys($details)));
        $tidy = [];

        foreach ($sections as $section) {
            $tidy[$section] = OnboardingSections::tidy($section, $details[$section]);
        }

        if (array_key_exists('is_fresher', $details)) {
            $tidy['is_fresher'] = $details['is_fresher'] === null ? null : (bool) $details['is_fresher'];
        }

        if (($tidy['is_fresher'] ?? false) === true) {
            $tidy['previous_employment'] = [];
        }

        $this->validate($tidy, $sections);

        return DB::transaction(function () use ($candidate, $tidy, $by): array {
            $detail = $this->locked($candidate);

            if ($by !== null && ! $this->isOpenFor($by)) {
                throw new DomainException('These details are already submitted. Ask your recruiter to open them again.');
            }

            $before = $detail->details();
            $after = [...$before, ...$tidy];
            $changed = array_values(array_filter(array_keys($tidy), fn (string $section): bool => ($before[$section] ?? null) != $after[$section]));

            if ($changed === []) {
                return [];
            }

            $detail->fill(['details_encrypted' => $after, 'details_verified_at' => null, 'details_verified_by' => null])->save();

            $record = fn () => AuditLog::record($candidate, 'onboarding_details_updated', null, ['sections' => $changed]);
            $by !== null ? AuditLog::asCandidate($by, $record) : $record();
            $this->outbox->onboardingDetailsSaved($candidate);
            $this->noteWhetherAllIn($candidate);

            return $changed;
        });
    }

    /**
     * The candidate has filled in everything: the recruiter is told, and the joining's documents count as submitted.
     *
     * @throws DomainException naming what is missing
     */
    public function submit(CandidatePortalAccount $account): void
    {
        $candidate = $account->candidate;
        $missing = $this->missing($candidate, $this->requiredSections());

        if ($missing !== []) {
            throw new DomainException('Still needed — '.implode(' ', OnboardingSections::lines($missing)));
        }

        if (($awaited = $this->awaitedCopies($candidate)) !== []) {
            throw new DomainException('Still needed — a new copy of: '.implode(', ', array_map(fn (DocumentType $type): string => $type->label(), $awaited)).'.');
        }

        $joining = DB::transaction(function () use ($account, $candidate): CandidateJoining {
            $detail = $this->locked($candidate);
            $joining = $this->askableJoining((int) $candidate->id);

            if ($joining === null || $detail->requested_at === null || $detail->submitted_at !== null) {
                throw new DomainException('These details are already submitted.');
            }

            $detail->fill(['submitted_at' => now(), 'correction_note' => null])->save();

            if (in_array($joining->documents_status, [DocumentStatus::Pending, DocumentStatus::Rejected], true) && $this->documentTypes($candidate) !== []) {
                $joining->update(['documents_status' => DocumentStatus::Submitted]);
            }

            app(JoiningVerificationService::class)->settleDocuments($joining);

            AuditLog::asCandidate($account, fn () => AuditLog::record($candidate, 'preboarding_submitted', null, ['submitted_at' => $detail->submitted_at->toIso8601String()]));
            $this->timeline->record($candidate, TimelineEventType::ProfileUpdated, 'You submitted your joining details', source: TimelineSource::CandidatePortal,
                visibility: TimelineVisibility::Candidate, actor: $account);

            return $joining;
        });

        $this->notifications->alert(
            $joining->candidateApplication->recruiter?->user,
            'Joining',
            'Joining details submitted',
            "{$candidate->full_name} filled in their joining details. Verify the documents and the details, add the employment details, then hand over.",
            'success',
            CandidateJoiningResource::getUrl('onboarding', ['record' => $joining]),
            "preboarding-submitted-{$joining->id}-".now()->timestamp,
        );
    }

    /**
     * Notes when nothing is missing any more, so that the recruiter sees it is their turn although the candidate has not
     * pressed Submit, and takes it back once something is missing again. Called for every change of the details and the
     * documents. What the recruiter asked to have put right counts only once the candidate submits.
     */
    public function noteWhetherAllIn(Candidate $candidate): void
    {
        $detail = $this->of($candidate);

        if (! $detail->exists) {
            return;
        }

        $isAllIn = blank($detail->correction_note) && $this->missing($candidate, $this->requiredSections()) === [] && $this->awaitedCopies($candidate) === [];

        if ($isAllIn !== ($detail->all_in_at !== null)) {
            CandidateOnboardingDetail::query()->whereKey($detail->id)->update(['all_in_at' => $isAllIn ? now() : null]);
        }
    }

    /**
     * What is still needed in $required, by section.
     *
     * @param  list<string>  $required
     * @return array<string, list<string>>
     */
    public function missing(Candidate $candidate, array $required): array
    {
        return OnboardingSections::missing($candidate, $this->of($candidate)->details(), $this->documentTypes($candidate), $required);
    }

    /**
     * The sections a hand-over waits for (without a HumIQ connection: the usual ones).
     *
     * @return list<string>
     */
    public function requiredSections(): array
    {
        return array_values(array_intersect(array_keys(OnboardingSections::LABELS), app(HumiqHandovers::class)->required()));
    }

    /**
     * The candidate's upload places, with what is there already (OnboardingSections::documentPlaces()) and whether a new
     * copy is wanted there. Somebody in their first job sees the places of earlier jobs only when a paper from one was
     * sent back.
     *
     * @return list<array{type: DocumentType, types: list<DocumentType>, label: string, help: string, needed: bool, given: bool, again: bool}>
     */
    public function documentPlaces(Candidate $candidate): array
    {
        $awaited = array_map(fn (DocumentType $type): DocumentCategory => $type->category(), $this->awaitedCopies($candidate));

        $places = OnboardingSections::documentPlaces(
            $this->documentTypes($candidate),
            OnboardingSections::isFresher($candidate, $this->of($candidate)->details())
                && array_intersect(array_column($awaited, 'value'), [DocumentCategory::Experience->value, DocumentCategory::Salary->value]) === [],
            in_array(OnboardingSections::DOCUMENTS, $this->requiredSections(), true),
        );

        return array_map(fn (array $place): array => [...$place, 'again' => in_array($place['type']->category(), $awaited, true)], $places);
    }

    /**
     * How many files the candidate sent for this joining as "Resume" or "Other", which may hold the documents that seem to
     * be missing (DocumentSorting).
     */
    public function filesToSort(CandidateJoining $joining): int
    {
        return CandidateDocument::query()->where('candidate_joining_id', $joining->id)
            ->whereIn('document_type', array_filter(DocumentType::cases(), fn (DocumentType $type): bool => $type->isCatchAll()))
            ->whereNull('sorted_at')->whereNotNull('file_path')
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', DocumentStatus::Rejected))
            ->count();
    }

    /**
     * @return list<DocumentType>
     */
    private function documentTypes(Candidate $candidate): array
    {
        return CandidateDocument::query()->where('candidate_id', $candidate->id)
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', DocumentStatus::Rejected))
            ->get(['id', 'document_type'])->pluck('document_type')->unique()->values()->all();
    }

    private function locked(Candidate $candidate): CandidateOnboardingDetail
    {
        // The candidate's row stands in while there is no record yet, so two first saves wait for each other.
        Candidate::query()->withTrashed()->whereKey($candidate->id)->lockForUpdate()->first();

        return $this->of($candidate);
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  list<string>  $sections
     */
    private function validate(array $details, array $sections): void
    {
        $rules = [];
        $names = [];

        foreach ($sections as $section) {
            $rules += OnboardingSections::rules($section, $details);
            $names += OnboardingSections::attributes($section);
        }

        Validator::make($details, $rules, [
            '*.pan.regex' => 'The PAN is ten characters, like ABCDE1234F.',
            '*.*.postal_code.regex' => 'The :attribute is not valid'.(ClientRegion::isIndia() ? ': six digits in India.' : '.'),
        ], $names)->validate();
    }
}
