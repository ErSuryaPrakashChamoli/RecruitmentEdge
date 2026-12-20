<?php

namespace App\Services;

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
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Preboarding: a selected candidate's details for the HR system (OnboardingSections), asked from the candidate through
 * their portal and completed by the recruiter, before RMS hands the hire over to HumIQ.
 *
 * - request() emails the candidate the link and opens the form; asked again, it reopens a submitted one;
 * - save() keeps any section, half finished or not: what is written must be well formed, nothing has to be there;
 * - submit() is the candidate's "this is all": only once nothing is missing. The form is then closed to them.
 *
 * Who filled what is audited by section, never by value. A change after the hand-over goes to HumIQ (HumiqOutbox).
 */
class CandidateOnboardingService
{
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
     * Whether the candidate was asked for their details and can still change them.
     */
    public function isOpenFor(CandidatePortalAccount $account): bool
    {
        $detail = CandidateOnboardingDetail::query()->where('candidate_id', $account->candidate_id)->first();

        return $detail?->requested_at !== null && $detail->submitted_at === null && $this->openJoining((int) $account->candidate_id) !== null;
    }

    /**
     * Emails the candidate the preboarding link: to set a password first if they have none. The link is never shown to
     * staff (CandidatePortalService::invite()).
     *
     * @throws DomainException when the person is no longer to join, or has no usable email address
     */
    public function request(CandidateJoining $joining, ?Employee $actor): void
    {
        if (! in_array($joining->status, [JoiningStatus::Expected, JoiningStatus::Confirmed], true)) {
            throw new DomainException("The joining is {$joining->status->label()}: there is nothing left to ask the candidate.");
        }

        $candidate = $joining->candidateApplication->candidate;

        $account = DB::transaction(function () use ($candidate, $actor): CandidatePortalAccount {
            $account = $this->portal->grantAccess($candidate, $actor);
            $detail = $this->locked($candidate);
            $again = $detail->requested_at !== null;
            $detail->fill(['requested_at' => now(), 'requested_by' => $actor?->id, 'submitted_at' => null])->save();

            AuditLog::record($candidate, $again ? 'preboarding_requested_again' : 'preboarding_requested', null, ['email' => $account->email]);
            $this->timeline->record($candidate, TimelineEventType::PortalAccess, $again ? 'Asked again for the joining details' : 'Asked for the joining details',
                source: TimelineSource::Recruiter, actor: $actor);

            return $account;
        });

        $hasPassword = filled($account->getRawOriginal('password'));

        Mail::to($account->email)->send(new CandidatePreboardingLink(
            $candidate->full_name,
            $hasPassword ? route('portal.preboarding.show') : $this->portal->passwordLink($account),
            $hasPassword,
            $joining->expected_doj?->format('j F Y'),
        ));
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

            $detail->details_encrypted = $after;
            $detail->save();

            $record = fn () => AuditLog::record($candidate, 'onboarding_details_updated', null, ['sections' => $changed]);
            $by !== null ? AuditLog::asCandidate($by, $record) : $record();
            $this->outbox->onboardingDetailsSaved($candidate);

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

        $joining = DB::transaction(function () use ($account, $candidate): CandidateJoining {
            $detail = $this->locked($candidate);
            $joining = $this->openJoining((int) $candidate->id);

            if ($joining === null || $detail->requested_at === null || $detail->submitted_at !== null) {
                throw new DomainException('These details are already submitted.');
            }

            $detail->fill(['submitted_at' => now()])->save();

            if ($joining->documents_status === DocumentStatus::Pending && $this->documentTypes($candidate) !== []) {
                $joining->update(['documents_status' => DocumentStatus::Submitted]);
            }

            AuditLog::asCandidate($account, fn () => AuditLog::record($candidate, 'preboarding_submitted', null, ['submitted_at' => $detail->submitted_at->toIso8601String()]));
            $this->timeline->record($candidate, TimelineEventType::ProfileUpdated, 'You submitted your joining details', source: TimelineSource::CandidatePortal,
                visibility: TimelineVisibility::Candidate, actor: $account);

            return $joining;
        });

        $this->notifications->alert(
            $joining->candidateApplication->recruiter?->user,
            'Joining',
            'Joining details submitted',
            "{$candidate->full_name} filled in their joining details. Check them, add the employment details and hand over.",
            'success',
            CandidateJoiningResource::getUrl('onboarding', ['record' => $joining]),
            "preboarding-submitted-{$joining->id}-".now()->timestamp,
        );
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
