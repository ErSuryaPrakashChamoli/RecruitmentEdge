<?php

namespace App\Services;

use App\Filament\Resources\Offers\OfferResource;
use App\Jobs\ConvertOfferLetterJob;
use App\Jobs\MakeSignedOfferLetterJob;
use App\Logging\SensitiveDataRedactor;
use App\Models\AuditLog;
use App\Models\Offer;
use App\Models\OfferAcceptance;
use App\Models\OfferLetter;
use App\Models\OfferLetterConversion;
use App\Models\OfferLetterTemplate;
use App\Models\OfferLetterTemplateVersion;
use App\Models\OfferRevision;
use App\Models\SigningAuthority;
use App\Services\Tenancy\TenantCache;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantStorage;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Phase 8.6 (D8.6-010): issues the offer letter once — when the offer is released (revision 1) and
 * when a revision is released — and serves that stored letter from then on. The PDF, its SHA-256,
 * the source (custom wording, template, built-in) and the exact template version are recorded, so
 * a later template edit, default change or data change never alters a letter the candidate
 * received. The letter is issued with the signatures of who signs it for the company; the audit log says who they were.
 *
 * Offers released before Phase 8.6 have no stored letter: their download is regenerated from the
 * current data and marked as such (never back-filled).
 *
 * Every letter is also kept with the candidate's place to sign still open (signable_path), and the copy the candidate
 * signs is made from it (makeSignedLetter(), owner 2026-12-23): it is the letter they read, with their signature.
 */
class OfferLetterIssuanceService
{
    /** Seconds LibreOffice gets while somebody waits for a download: well below the 100 after which Cloudflare gives up. */
    private const int DOWNLOAD_SECONDS = 25;

    /** Seconds LibreOffice gets after a page is sent: a server that holds the page till then still answers before Cloudflare gives up. */
    private const int AFTER_PAGE_SECONDS = 60;

    /** Minutes a letter being made after a page is waited for before it is started again, as that page may have been cut off. */
    private const int RESTART_MINUTES = 5;

    /** Tries of a conversion after pages before it fails, as ConvertOfferLetterJob::$tries. */
    private const int TRIES = 3;

    public function __construct(
        private readonly OfferLetterRenderer $renderer,
        private readonly WordToPdfConverter $converter,
        private readonly WorkerHeartbeat $workers,
    ) {}

    /**
     * Render and store the letter for the offer's current terms. Called inside the release
     * transaction; the stored file is removed again if the transaction fails afterwards.
     *
     * Phase 8.9 (P89-PERF-024): a Word letter is filled now — its content is fixed at release — and
     * stored as a pending conversion; ConvertOfferLetterJob produces the PDF after the release commits
     * and issues the letter then (returns null here). Rich-text and built-in letters (DomPDF, fast)
     * are issued at once, as before.
     */
    public function issue(Offer $offer, ?OfferRevision $revision = null, ?int $issuedBy = null): ?OfferLetter
    {
        $offer->loadMissing([
            'candidateApplication.candidate',
            'candidateApplication.recruiter',
            'candidateApplication.requisition.department',
            'candidateApplication.requisition.designation',
            'candidateApplication.requisition.location',
            'designation',
            'location',
            'offerLetterTemplate',
        ]);

        $source = $this->renderer->sourceFor($offer);
        $template = in_array($source, ['word', 'rich_text'], true) ? $this->renderer->templateFor($offer) : null;
        $version = $template?->ensureCurrentVersion($issuedBy);
        $signatories = array_filter($this->renderer->signatoriesOf($offer));

        if ($signatories !== []) {
            AuditLog::record($offer, 'offer_letter_signed', null, [
                'revision' => $revision?->revision ?? 1,
                'signed_by' => array_map(fn (SigningAuthority $person): string => $person->label(), $signatories),
            ]);
        }

        if ($source === 'word' && $template !== null) {
            $this->queueConversion($offer, $revision, $template->id, $version?->id, $issuedBy, $template);

            return null;
        }

        ['pdf' => $pdf, 'signable' => $signable] = $this->renderer->issuable($offer);
        $path = TenantStorage::path(OfferLetter::DIRECTORY)."/{$offer->id}/".($revision?->revision ?? 1).'-'.Str::uuid().'.pdf';
        $signablePath = (string) preg_replace('/\.pdf$/', '.signable.html', $path);

        Storage::disk('local')->put($path, $pdf);
        Storage::disk('local')->put($signablePath, $signable);

        try {
            $letter = OfferLetter::query()->create([
                'offer_id' => $offer->id,
                'offer_revision_id' => $revision?->id,
                'revision' => $revision?->revision ?? 1,
                'source' => $source,
                'offer_letter_template_id' => $template?->id,
                'offer_letter_template_version_id' => $version?->id,
                'file_path' => $path,
                'signable_path' => $signablePath,
                'sha256' => hash('sha256', $pdf),
                'size' => strlen($pdf),
                'issued_by' => $issuedBy,
                'issued_at' => now(),
            ]);

            AuditLog::record($offer, 'offer_letter_issued', null, [
                'offer_letter_id' => $letter->id,
                'revision' => $letter->revision,
                'source' => $source,
                'template_id' => $template?->id,
                'template_version' => $version?->version,
                'sha256' => $letter->sha256,
            ]);
        } catch (Throwable $e) {
            Storage::disk('local')->delete([$path, $signablePath]);

            throw $e;
        }

        return $letter;
    }

    /**
     * Stores the filled Word letter and records its pending conversion; the job is queued once the
     * release commits.
     */
    private function queueConversion(Offer $offer, ?OfferRevision $revision, int $templateId, ?int $versionId, ?int $issuedBy, OfferLetterTemplate $template): OfferLetterConversion
    {
        $signable = $this->renderer->fillWordTemplate($template, $offer, signed: true, forSigning: true);
        $path = TenantStorage::path(OfferLetter::DIRECTORY)."/{$offer->id}/".($revision?->revision ?? 1).'-'.Str::uuid().'.docx';
        $signablePath = (string) preg_replace('/\.docx$/', '.signable.docx', $path);

        try {
            $filled = $this->renderer->withBlankPlaceToSign($signable);
            Storage::disk('local')->put($path, (string) file_get_contents($filled));
            Storage::disk('local')->put($signablePath, (string) file_get_contents($signable));
        } finally {
            File::delete(array_filter([$signable, $filled ?? null]));
        }

        try {
            $conversion = OfferLetterConversion::query()->create([
                'offer_id' => $offer->id,
                'offer_revision_id' => $revision?->id,
                'revision' => $revision?->revision ?? 1,
                'offer_letter_template_id' => $templateId,
                'offer_letter_template_version_id' => $versionId,
                'document_path' => $path,
                'signable_path' => $signablePath,
                'status' => OfferLetterConversion::PENDING,
                'issued_by' => $issuedBy,
                'requested_at' => now(),
            ]);
        } catch (Throwable $e) {
            Storage::disk('local')->delete([$path, $signablePath]);

            throw $e;
        }

        $this->convertSoon($conversion->id);

        return $conversion;
    }

    /**
     * Has a pending Word letter converted once the release commits: by the documents queue, or right after the page is sent
     * where no worker serving that queue has been heard of lately (owner, 2026-12-25: the live server has none, and the
     * letter stayed "being prepared"). Never inside the request, except with the sync queue.
     */
    private function convertSoon(int $conversionId): void
    {
        if ($this->workers->runnerOf('documents') !== 'after-page') {
            ConvertOfferLetterJob::dispatch($conversionId)->afterCommit();

            return;
        }

        Cache::put(TenantCache::key(self::startedKey('conversion', $conversionId)), now()->getTimestamp(), now()->addMinutes(self::RESTART_MINUTES));
        DB::afterCommit(fn () => $this->afterThePage('conversion', $conversionId, fn () => $this->convertNow($conversionId)));
    }

    /**
     * Where somebody waits for a letter still being converted: starts it after the page where no worker would do it and
     * nobody started it in the last minutes, such as one released while only a worker could.
     */
    public function hurry(OfferLetterConversion $conversion): void
    {
        if ($conversion->isPending() && $this->startsAfterThePage('conversion', $conversion->id)) {
            $this->afterThePage('conversion', $conversion->id, fn () => $this->convertNow($conversion->id));
        }
    }

    /**
     * Converts a pending Word letter now: the work of a page after it is sent. A failure leaves it pending for the next
     * page, till its tries are spent; then it fails as on the queue.
     */
    public function convertNow(int $conversionId): void
    {
        $conversion = OfferLetterConversion::query()->find($conversionId);

        if ($conversion === null || ! $conversion->isPending()) {
            return;
        }

        $conversion->increment('attempts');

        try {
            $this->completeConversion($conversion, self::AFTER_PAGE_SECONDS);
        } catch (Throwable $e) {
            report($e);

            if ($conversion->attempts >= self::TRIES) {
                $this->failConversion($conversionId, (string) SensitiveDataRedactor::text(mb_substr($e->getMessage(), 0, 250)));
            }
        } finally {
            Cache::forget(TenantCache::key(self::startedKey('conversion', $conversionId)));
        }
    }

    /**
     * Converts a pending Word letter to its PDF and issues the immutable offer letter, with the
     * release time as its issue time. Run by ConvertOfferLetterJob.
     */
    public function completeConversion(OfferLetterConversion $conversion, ?int $seconds = null): ?OfferLetter
    {
        $docx = Storage::disk('local')->path($conversion->document_path);
        $pdf = ($seconds !== null ? $this->converter->within($seconds) : $this->converter)->convert($docx);
        $path = preg_replace('/\.docx$/', '.pdf', $conversion->document_path) ?? $conversion->document_path.'.pdf';

        Storage::disk('local')->put($path, $pdf);

        try {
            return DB::transaction(function () use ($conversion, $pdf, $path): ?OfferLetter {
                $locked = OfferLetterConversion::query()->whereKey($conversion->id)->lockForUpdate()->first();

                if ($locked === null || ! $locked->isPending()) {
                    Storage::disk('local')->delete($path);

                    return null;
                }

                $letter = OfferLetter::query()->create([
                    'offer_id' => $locked->offer_id,
                    'offer_revision_id' => $locked->offer_revision_id,
                    'revision' => $locked->revision,
                    'source' => 'word',
                    'offer_letter_template_id' => $locked->offer_letter_template_id,
                    'offer_letter_template_version_id' => $locked->offer_letter_template_version_id,
                    'file_path' => $path,
                    'signable_path' => $locked->signable_path,
                    'sha256' => hash('sha256', $pdf),
                    'size' => strlen($pdf),
                    'issued_by' => $locked->issued_by,
                    'issued_at' => $locked->requested_at,
                ]);

                $locked->update(['status' => OfferLetterConversion::ISSUED, 'offer_letter_id' => $letter->id, 'completed_at' => now(), 'error' => null]);

                AuditLog::record($locked->offer, 'offer_letter_issued', null, [
                    'offer_letter_id' => $letter->id,
                    'revision' => $letter->revision,
                    'source' => 'word',
                    'template_id' => $letter->offer_letter_template_id,
                    'template_version' => $locked->offer_letter_template_version_id !== null ? OfferLetterTemplateVersion::query()->whereKey($locked->offer_letter_template_version_id)->value('version') : null,
                    'sha256' => $letter->sha256,
                    'converted_after_release' => true,
                ]);

                return $letter;
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($path);

            throw $e;
        }
    }

    /**
     * A conversion whose retries are spent: marked failed (redacted reason), audited, and the releaser
     * is alerted — the released offer stands; the letter can be issued again by re-releasing a revision.
     */
    public function failConversion(int $conversionId, string $reason): void
    {
        $conversion = OfferLetterConversion::query()->find($conversionId);

        if ($conversion === null || ! $conversion->isPending()) {
            return;
        }

        $conversion->update(['status' => OfferLetterConversion::FAILED, 'error' => mb_substr($reason, 0, 255), 'completed_at' => now()]);
        AuditLog::record($conversion->offer, 'offer_letter_conversion_failed', null, ['conversion_id' => $conversion->id, 'revision' => $conversion->revision]);

        app(NotificationDispatchService::class)->alert(
            $conversion->issuer?->user,
            'Offers',
            'Offer letter could not be produced',
            "The PDF of offer {$conversion->offer?->offer_code} (revision {$conversion->revision}) could not be produced; the offer itself is released. Ask an administrator to check the Word template and conversion service.",
            'danger',
            OfferResource::getUrl('view', ['record' => $conversion->offer_id]),
            "offer-letter-conversion-failed-{$conversion->id}",
        );
    }

    /**
     * Makes the candidate's signed copy of the letter they accepted: the issued letter, from its copy with the place to sign
     * still open, with their signature, name and the time they signed. A Word letter is converted here, so this runs on the
     * documents queue for one (MakeSignedOfferLetterJob), or after the page (signSoon()); a DomPDF letter right after the
     * acceptance.
     */
    public function makeSignedLetter(OfferAcceptance $acceptance, ?int $seconds = null): void
    {
        $signable = $acceptance->letter?->signable_path;

        if ($acceptance->signed_letter_status === OfferAcceptance::READY) {
            return;
        }

        if (blank($signable) || ! Storage::disk('local')->exists($signable)) {
            $acceptance->update(['signed_letter_status' => OfferAcceptance::UNAVAILABLE]);

            return;
        }

        $signOff = $acceptance->signOff();

        if (str_ends_with($signable, '.docx')) {
            $signed = $this->renderer->signWordLetter(Storage::disk('local')->path($signable), $signOff);

            try {
                $pdf = ($seconds !== null ? $this->converter->within($seconds) : $this->converter)->convert($signed);
            } finally {
                File::delete($signed);
            }
        } else {
            $pdf = $this->renderer->signedPdf((string) Storage::disk('local')->get($signable), $signOff);
        }

        $path = TenantStorage::path(OfferLetter::DIRECTORY)."/{$acceptance->offer_id}/{$acceptance->revision}-signed-".Str::uuid().'.pdf';
        Storage::disk('local')->put($path, $pdf);

        $acceptance->update([
            'signed_letter_status' => OfferAcceptance::READY,
            'signed_letter_path' => $path,
            'signed_letter_sha256' => hash('sha256', $pdf),
            'signed_letter_size' => strlen($pdf),
            'error' => null,
        ]);

        AuditLog::record($acceptance->offer, 'offer_letter_signed_by_candidate', null, [
            'offer_acceptance_id' => $acceptance->id,
            'offer_letter_id' => $acceptance->offer_letter_id,
            'revision' => $acceptance->revision,
            'sha256' => $acceptance->signed_letter_sha256,
        ]);
    }

    /**
     * Has the signed copy of a Word letter made once the acceptance commits: by the documents queue, or right after the page
     * is sent where no worker serving that queue has been heard of lately.
     */
    public function signSoon(int $acceptanceId): void
    {
        if ($this->workers->runnerOf('documents') !== 'after-page') {
            MakeSignedOfferLetterJob::dispatch($acceptanceId)->afterCommit();

            return;
        }

        Cache::put(TenantCache::key(self::startedKey('signing', $acceptanceId)), now()->getTimestamp(), now()->addMinutes(self::RESTART_MINUTES));
        DB::afterCommit(fn () => $this->afterThePage('signing', $acceptanceId, fn () => $this->signNow($acceptanceId)));
    }

    /**
     * Where the candidate waits for their signed copy: starts it after the page as hurry() does a letter.
     */
    public function hurrySigning(OfferAcceptance $acceptance): void
    {
        if ($acceptance->signed_letter_status === OfferAcceptance::PENDING && $this->startsAfterThePage('signing', $acceptance->id)) {
            $this->afterThePage('signing', $acceptance->id, fn () => $this->signNow($acceptance->id));
        }
    }

    /**
     * Has a signed copy that is missing made once more, for staff who need it: one that could not be made, or one nobody
     * makes because no worker runs and the candidate does not open their page again.
     */
    public function signAgain(OfferAcceptance $acceptance): void
    {
        if (! $acceptance->awaitsSignedLetter()) {
            return;
        }

        $acceptance->update(['signed_letter_status' => OfferAcceptance::PENDING, 'error' => null]);
        AuditLog::record($acceptance->offer, 'offer_letter_signing_restarted', null, ['offer_acceptance_id' => $acceptance->id, 'revision' => $acceptance->revision]);

        $this->signSoon($acceptance->id);
    }

    /**
     * Makes the signed copy now: the work of a page after it is sent. A failure is kept as on the queue; the acceptance stands.
     */
    public function signNow(int $acceptanceId): void
    {
        $acceptance = OfferAcceptance::query()->find($acceptanceId);

        if ($acceptance === null || $acceptance->signed_letter_status !== OfferAcceptance::PENDING) {
            return;
        }

        try {
            $this->makeSignedLetter($acceptance, self::AFTER_PAGE_SECONDS);
        } catch (Throwable $e) {
            report($e);
            $this->failSignedLetter($acceptanceId, (string) SensitiveDataRedactor::text(mb_substr($e->getMessage(), 0, 250)));
        } finally {
            Cache::forget(TenantCache::key(self::startedKey('signing', $acceptanceId)));
        }
    }

    /**
     * Whether work on a letter is to be started after this page: nobody but the page would do it, and it was not started in
     * the last minutes. Marks it started.
     */
    private function startsAfterThePage(string $work, int $id): bool
    {
        return $this->workers->runnerOf('documents') === 'after-page'
            && Cache::add(TenantCache::key(self::startedKey($work, $id)), now()->getTimestamp(), now()->addMinutes(self::RESTART_MINUTES));
    }

    /**
     * Runs the work once the page is sent, for the client of this request, so that nobody waits for LibreOffice.
     */
    private function afterThePage(string $work, int $id, Closure $callback): void
    {
        $tenant = TenantContext::current()->tenant();

        defer(fn () => $tenant !== null ? TenantContext::current()->run($tenant, $callback) : $callback(), "offer-letter-{$work}-{$id}");
    }

    /**
     * The name of the mark that work on a letter was started; put under the client with TenantCache::key().
     */
    private static function startedKey(string $work, int $id): string
    {
        return "offer-letter-{$work}-started:{$id}";
    }

    /**
     * The signed copy could not be made: the acceptance stands, with its signature; staff still have the issued letter.
     */
    public function failSignedLetter(int $acceptanceId, string $reason): void
    {
        $acceptance = OfferAcceptance::query()->find($acceptanceId);

        if ($acceptance === null || $acceptance->signed_letter_status === OfferAcceptance::READY) {
            return;
        }

        $acceptance->update(['signed_letter_status' => OfferAcceptance::FAILED, 'error' => mb_substr($reason, 0, 255)]);
        AuditLog::record($acceptance->offer, 'offer_letter_signing_failed', null, ['offer_acceptance_id' => $acceptance->id, 'revision' => $acceptance->revision]);
    }

    /**
     * The newest pending Word-letter conversion of the offer that is not yet issued, if any.
     */
    public function pendingConversionFor(Offer $offer): ?OfferLetterConversion
    {
        return OfferLetterConversion::query()->where('offer_id', $offer->id)->where('status', OfferLetterConversion::PENDING)->latest('id')->first();
    }

    /**
     * The letter issued most recently for the offer, or null for offers released before 8.6 (or
     * never released).
     */
    public function latestFor(Offer $offer): ?OfferLetter
    {
        return OfferLetter::query()->where('offer_id', $offer->id)->orderByDesc('issued_at')->orderByDesc('id')->first();
    }

    /**
     * The letter to hand out: the stored issued letter when there is one (verified against its hash),
     * otherwise a letter rendered now from current data.
     *
     * Always a PDF (owner, 2026-12-25): a Word letter that is not issued yet, such as a draft's, is converted here, in the
     * request of the person who downloads it. A release never converts in its request; callers check pendingConversionFor()
     * first, so a letter still being produced is never answered with an older one.
     *
     * @return array{pdf: string, issued: OfferLetter|null}
     */
    public function pdfFor(Offer $offer): array
    {
        $letter = $this->latestFor($offer);
        $stored = $letter?->contents();

        if ($stored !== null) {
            return ['pdf' => $stored, 'issued' => $letter];
        }

        if ($letter !== null) {
            report(new \RuntimeException("Issued offer letter {$letter->id} is missing or fails its integrity check."));
        }

        $template = $this->renderer->sourceFor($offer) === 'word' ? $this->renderer->templateFor($offer) : null;

        if ($template === null) {
            return ['pdf' => $this->renderer->pdf($offer), 'issued' => null];
        }

        $filled = $this->renderer->fillWordTemplate($template, $offer);

        try {
            return ['pdf' => $this->converter->within(self::DOWNLOAD_SECONDS)->convert($filled), 'issued' => null];
        } finally {
            File::delete($filled);
        }
    }
}
