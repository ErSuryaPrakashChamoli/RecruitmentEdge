<?php

namespace App\Services\InformationSheets;

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\RequisitionStatus;
use App\Enums\TimelineEventType;
use App\Enums\TimelineSource;
use App\Enums\TimelineVisibility;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\InformationSheets\InformationSheetResource;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateSource;
use App\Models\Employee;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use App\Services\CandidateDuplicateDetector;
use App\Services\CandidateIdentityNormalizer;
use App\Services\CandidateTimelineService;
use App\Services\Distribution\CareerApplicationService;
use App\Services\Lifecycle\RowLock;
use App\Services\Metrics\MetricPeriod;
use App\Services\NotificationDispatchService;
use App\Services\SequenceCodeGenerator;
use App\Services\Tenancy\TenantCache;
use App\Services\Tenancy\TenantStorage;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Takes in a filled information sheet and makes it a candidate of the recruiter whose link it came through, with an
 * application when a position was chosen, so the recruiter goes straight on to screening and interview.
 *
 * The form is anonymous, so contact details that already belong to a candidate prove nothing (SEC-88-01, as on the
 * career site): that sheet is kept but touches nobody's record until somebody who may open that candidate adds it, or
 * somebody who may override a duplicate makes a new one. Only a link sent from a candidate's own page is trusted to be
 * theirs, and even that never changes their name, mobile or email. The page the candidate sees is the same either way.
 *
 * A form sent back for changes (InformationSheetLinks::askForChanges()) comes in here too: it replaces the sheet, and on
 * the candidate's record only what it changed, as staff may have corrected the rest since.
 */
class InformationSheetService
{
    public const string ORIGIN = 'information_form';

    public const string ALREADY_SENT = 'This form was already filled in. Ask your recruiter if something has to change.';

    private const string DISK = 'local';

    public function __construct(
        private readonly CandidateDuplicateDetector $duplicates,
        private readonly SequenceCodeGenerator $codes,
        private readonly CandidateTimelineService $timeline,
        private readonly NotificationDispatchService $notifications,
    ) {}

    /**
     * @param  CandidateInformationSheet|null  $requested  the sheet whose link was used; null: the recruiter's own link
     * @param  array<string, mixed>  $answers  SubmitInformationSheetRequest::answers()
     * @param  array<string, UploadedFile>  $files  SubmitInformationSheetRequest::uploads(); a form sent back has only the new ones
     * @param  string  $key  made by the form, the same for every try, so a repeat after a lost reply is not a second sheet
     *
     * @throws DomainException when it was already filled in, or cannot be saved just now
     */
    public function submit(Employee $recruiter, ?CandidateInformationSheet $requested, array $answers, array $files, string $key): CandidateInformationSheet
    {
        $identity = sha1(CandidateIdentityNormalizer::email($answers['email']).'|'.CandidateIdentityNormalizer::mobile($answers['mobile']));

        try {
            // Taken before the transaction, so a second sheet from the same person sees the candidate the first one made.
            return Cache::lock(TenantCache::key('information-sheet:').$identity, 60)->block(10, fn (): CandidateInformationSheet => $this->take($recruiter, $requested, $answers, $files, $key));
        } catch (LockTimeoutException) {
            throw new DomainException('Your form is still being saved. Please wait a moment and try again.');
        }
    }

    /**
     * A sheet held for a check belongs to the candidate its contact details matched.
     *
     * @throws DomainException when the user may not change that candidate
     */
    public function addToMatched(CandidateInformationSheet $sheet, User $user): CandidateInformationSheet
    {
        $matched = $sheet->matchedCandidate;

        if ($matched === null || ! $user->can('update', $matched)) {
            throw new DomainException('That candidate belongs to another recruiter. Ask your manager to check this form.');
        }

        return $this->settle($sheet, fn (): Candidate => $matched);
    }

    /**
     * A sheet held for a check is somebody else after all: they become a candidate of their own.
     *
     * @throws DomainException without the permission to create over a match, or without a reason
     */
    public function addAsNew(CandidateInformationSheet $sheet, User $user, string $reason): CandidateInformationSheet
    {
        if (! $user->can('candidates.override-duplicate')) {
            throw new DomainException('You may not create a candidate whose contact details already belong to someone.');
        }

        return $this->settle($sheet, function () use ($sheet, $user, $reason): Candidate {
            $candidate = $this->createCandidate($sheet);
            $this->duplicates->recordOverride($candidate, $this->duplicates->strongMatches($sheet->only(['full_name', 'mobile', 'email']), $candidate->id), $reason, $user->employee);

            return $candidate;
        });
    }

    /**
     * @param  array<string, mixed>  $answers
     * @param  array<string, UploadedFile>  $files
     */
    private function take(Employee $recruiter, ?CandidateInformationSheet $requested, array $answers, array $files, string $key): CandidateInformationSheet
    {
        $repeat = CandidateInformationSheet::query()->where('submission_key', $key)->first();

        if ($repeat !== null) {
            return $repeat;
        }

        $sheet = $requested ?? new CandidateInformationSheet(['recruiter_id' => $recruiter->id]);
        $folder = TenantStorage::path('information-sheets/'.($sheet->public_id ??= $sheet->newUniqueId()));
        $stored = [];

        foreach ($files as $name => $file) {
            $stored["{$name}_path"] = (string) $file->store($folder, self::DISK);
        }

        try {
            [$sheet, $replaced, $changed] = DB::transaction(function () use ($sheet, $answers, $stored, $key): array {
                if ($sheet->exists && ! RowLock::fresh($sheet)->isOpen()) {
                    throw new DomainException(self::ALREADY_SENT);
                }

                $known = $sheet->candidate;
                $changed = $sheet->submitted_at === null ? null : $sheet->changes_requested;
                // What the candidate's record already has from this sheet; nothing while nobody knows whose it is.
                $earlier = $changed !== null && $known !== null ? ['profile' => InformationSheetFields::profile($sheet->details()), 'resume_path' => $sheet->resume_path] : null;
                $replaced = array_filter($sheet->only(array_keys($stored)));
                $sheet->fill([
                    'full_name' => $answers['full_name'],
                    'mobile' => $answers['mobile'],
                    'email' => $answers['email'],
                    'requisition_id' => $sheet->requisition_id ?? $answers['requisition_id'] ?? null,
                    'source_id' => $sheet->source_id ?? $answers['source_id'] ?? null,
                    'details_encrypted' => InformationSheetFields::tidy($answers),
                    ...$stored,
                    'matched_candidate_id' => $known === null ? $this->duplicates->strongMatches($answers)->first()?->candidate->id : null,
                    'submission_key' => $key,
                    'submitted_at' => now(),
                    'changes_requested' => null,
                    'changes_note' => null,
                    'changes_requested_at' => null,
                ])->save();

                $notice = CareerApplicationService::privacyNotice();
                AuditLog::record($sheet, 'information_sheet_submitted', null, ['recruiter_id' => $sheet->recruiter_id, 'matched_candidate_id' => $sheet->matched_candidate_id, 'mobile_verified' => filled($answers['mobile_verified_at'] ?? null), ...($changed === null ? [] : ['changed' => $changed]), 'notice' => $notice, 'notice_sha256' => hash('sha256', $notice)]);

                if ($sheet->matched_candidate_id === null) {
                    $this->accept($sheet, $known ?? $this->createCandidate($sheet), $earlier);
                }

                // The candidate keeps the earlier resume (keepResume()).
                return [$sheet, $earlier === null ? $replaced : Arr::except($replaced, 'resume_path'), $changed !== null];
            });
        } catch (Throwable $e) {
            Storage::disk(self::DISK)->delete(array_values($stored));

            throw $e;
        }

        Storage::disk(self::DISK)->delete(array_values($replaced));
        $this->tellRecruiter($sheet, $changed);

        return $sheet;
    }

    /**
     * @param  callable(): Candidate  $candidate
     */
    private function settle(CandidateInformationSheet $sheet, callable $candidate): CandidateInformationSheet
    {
        return DB::transaction(function () use ($sheet, $candidate): CandidateInformationSheet {
            $fresh = CandidateInformationSheet::query()->whereKey($sheet->id)->lockForUpdate()->firstOrFail();

            if ($fresh->submitted_at === null || $fresh->candidate_id !== null) {
                throw new DomainException('This form no longer needs a check.');
            }

            $this->accept($fresh, $candidate());

            return $fresh;
        });
    }

    /**
     * The sheet belongs to $candidate: their profile, resume and application follow from it.
     *
     * @param  array{profile: array<string, mixed>, resume_path: string|null}|null  $earlier  what the sheet said before, when it was already theirs and has changed
     */
    private function accept(CandidateInformationSheet $sheet, Candidate $candidate, ?array $earlier = null): void
    {
        $profile = InformationSheetFields::profile($sheet->details());

        if ($earlier !== null) {
            $candidate->fill(array_filter($profile, fn (mixed $value, string $field): bool => $value !== $earlier['profile'][$field], ARRAY_FILTER_USE_BOTH));
        } elseif (! $candidate->wasRecentlyCreated) {
            $candidate->fill(array_filter($profile, fn (mixed $value): bool => $value !== null));
        }

        if ($earlier === null || $sheet->resume_path !== $earlier['resume_path']) {
            $this->keepResume($sheet, $candidate, $earlier['resume_path'] ?? null);
        }

        $candidate->save();

        $application = $this->application($sheet, $candidate);
        $sheet->fill(['candidate_id' => $candidate->id, 'matched_candidate_id' => null, 'candidate_application_id' => $application?->id])->save();

        AuditLog::record($sheet, 'information_sheet_accepted', null, ['candidate_id' => $candidate->id, 'application_id' => $application?->id]);
        $this->timeline->record($candidate, TimelineEventType::ProfileUpdated, $earlier === null ? 'You filled in your information form' : 'You changed your information form', source: TimelineSource::CandidatePortal,
            visibility: TimelineVisibility::Candidate, related: ['application' => $application, 'subject' => $sheet], occurredAt: $sheet->submitted_at);
    }

    private function createCandidate(CandidateInformationSheet $sheet): Candidate
    {
        $source = $sheet->source ?? CandidateSource::activeByCode(CandidateSource::CODE_WEBSITE) ?? CandidateSource::query()->where('is_active', true)->orderBy('id')->firstOrFail();

        return Candidate::query()->create([
            ...InformationSheetFields::profile($sheet->details()),
            'candidate_code' => $this->codes->next('CAND'),
            'full_name' => $sheet->full_name,
            'mobile' => $sheet->mobile,
            'email' => $sheet->email,
            'source_id' => $source->id,
            'source_details' => 'Information form',
            'created_by' => $sheet->recruiter_id,
        ]);
    }

    /**
     * The first resume is the candidate's resume; a later one joins their documents, so neither is lost. The one a changed
     * form brings takes the place of the one that form brought before, and that one joins the documents instead.
     */
    private function keepResume(CandidateInformationSheet $sheet, Candidate $candidate, ?string $earlier): void
    {
        if ($sheet->resume_path === null) {
            return;
        }

        if ($candidate->resume_path === null) {
            $candidate->resume_path = $sheet->resume_path;

            return;
        }

        $replaces = $candidate->resume_path === $earlier;

        CandidateDocument::query()->create([
            'candidate_id' => $candidate->id,
            'document_type' => DocumentType::Resume,
            'file_path' => $replaces ? $earlier : $sheet->resume_path,
            'status' => DocumentStatus::Submitted,
            'remarks' => $replaces ? 'Earlier resume from the information form' : 'Uploaded with the information form',
        ]);

        if ($replaces) {
            $candidate->resume_path = $sheet->resume_path;
        }
    }

    /**
     * The candidate's application for the chosen position: the one they have, else a new one while the position is open.
     */
    private function application(CandidateInformationSheet $sheet, Candidate $candidate): ?CandidateApplication
    {
        if ($sheet->requisition_id === null) {
            return null;
        }

        $existing = CandidateApplication::query()->withTrashed()->where('candidate_id', $candidate->id)->where('requisition_id', $sheet->requisition_id)->first();

        if ($existing !== null || ! RecruitmentRequisition::query()->whereKey($sheet->requisition_id)->where('status', RequisitionStatus::Open)->exists()) {
            return $existing;
        }

        return CandidateApplication::query()->create([
            'application_code' => $this->codes->next('APP'),
            'candidate_id' => $candidate->id,
            'requisition_id' => $sheet->requisition_id,
            'recruiter_id' => $sheet->recruiter_id,
            'current_stage' => CandidateStage::Sourced,
            'application_date' => MetricPeriod::now()->toDateString(),
            'status' => ApplicationStatus::Active,
            'origin_channel' => self::ORIGIN,
            'remarks' => 'Filled in the information form',
        ]);
    }

    private function tellRecruiter(CandidateInformationSheet $sheet, bool $changed): void
    {
        $held = $sheet->candidate_id === null;
        $did = $changed ? 'changed their information form' : 'filled in your form';

        $this->notifications->alert(
            $sheet->recruiter?->user,
            'Candidates',
            match (true) {
                $held => 'Information form needs a check',
                $changed => 'Information form changed',
                default => 'Information form received',
            },
            $held
                ? "{$sheet->full_name} {$did}, but the mobile number or email already belongs to a candidate. Check whether it is the same person."
                : "{$sheet->full_name} {$did}. Open the candidate to take them forward.",
            $held ? 'warning' : 'success',
            $held ? InformationSheetResource::getUrl('view', ['record' => $sheet]) : CandidateResource::getUrl('view', ['record' => $sheet->candidate_id]),
            "information-sheet-{$sheet->id}".($changed ? "-{$sheet->submitted_at->timestamp}" : ''),
        );
    }
}
