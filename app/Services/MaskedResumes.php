<?php

namespace App\Services;

use App\Http\Controllers\PrivateFileController;
use App\Jobs\PrepareMaskedResumeJob;
use App\Models\Candidate;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantStorage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * The interviewer's copy of a candidate's resume (ResumeMasker) is made ahead, so that it opens at once (owner, 2026-12-22:
 * "i want it to produce instantly"): when an interview is booked, when the resume changes and when an interviewer opens the
 * interview's page. The documents queue worker makes it; where no worker is running, it is made right after the page that
 * asked for it has been sent (as LateReminders), so that no page waits for it; with the sync queue (tests), at once.
 *
 * The copy is kept in the tenant's masked-resumes area, named after the resume it was made from: a new resume gets a new
 * copy and the old one is removed. A marker beside it says it is being made, another that it could not be made; the second
 * holds further tries off for a while, so that a broken file is not read again on every click. A marker holds the time
 * it was written by the app's clock (writeMarker()), not the file's own time, so that it reads the same under a test's
 * clock or on a storage server whose clock differs from this one's.
 */
class MaskedResumes
{
    public const string AREA = 'masked-resumes';

    /** Minutes a copy being made is waited for before it is started again, as its worker may have been lost. */
    private const int MAKING_MINUTES = 3;

    /** Minutes after a failure before the copy is tried again: Ghostscript or Tesseract may have been installed since. */
    private const int RETRY_MINUTES = 10;

    public function __construct(private ResumeMasker $masker, private WorkerHeartbeat $workers) {}

    /**
     * The resume an interviewer of the candidate reads the copy of: the candidate's own, else their information form's.
     */
    public static function sourcePath(Candidate $candidate): ?string
    {
        return $candidate->resume_path ?? $candidate->informationSheets()->first()?->resume_path;
    }

    /**
     * Where the copy of a resume is kept.
     */
    public static function copyPath(string $source): string
    {
        return TenantStorage::path(self::AREA).'/'.hash('sha256', ResumeMasker::VERSION.'|'.$source).'.pdf';
    }

    /**
     * The stored copy of the candidate's resume, ready to send, or null.
     */
    public function ready(Candidate $candidate): ?string
    {
        $source = self::sourcePath($candidate);

        return $source !== null && $this->disk()->exists($copy = self::copyPath($source)) ? $copy : null;
    }

    /**
     * Whether the copy of the candidate's resume could not be made lately.
     */
    public function hasFailed(Candidate $candidate): bool
    {
        $source = self::sourcePath($candidate);

        return $source !== null && $this->isRecent(self::copyPath($source).'.failed', self::RETRY_MINUTES);
    }

    /**
     * Has the copy made, unless it is there, being made, or failed lately.
     */
    public function prepare(Candidate $candidate): void
    {
        $source = self::sourcePath($candidate);

        if ($source === null || $this->ready($candidate) !== null || $this->isRecent(self::copyPath($source).'.making', self::MAKING_MINUTES) || $this->hasFailed($candidate)) {
            return;
        }

        if ($this->maker() !== 'after-page') {
            PrepareMaskedResumeJob::dispatch($candidate->getKey());

            return;
        }

        $tenant = TenantContext::current()->tenant();
        $candidateId = (int) $candidate->getKey();

        defer(fn () => TenantContext::current()->run($tenant, function () use ($candidateId): void {
            $candidate = Candidate::query()->find($candidateId);

            if ($candidate !== null) {
                $this->make($candidate);
            }
        }), 'masked-resume-'.$candidateId);
    }

    /**
     * Makes the copy of the candidate's resume now, unless it is there: the work of the job, or of the page after it is sent.
     */
    public function make(Candidate $candidate): void
    {
        $source = self::sourcePath($candidate);
        $disk = $this->disk();

        if ($source === null || ! $disk->exists($source) || $disk->exists($copy = self::copyPath($source))) {
            return;
        }

        $this->writeMarker($copy.'.making');

        try {
            $masked = $this->masker->mask($source);

            if ($masked === null) {
                $this->writeMarker($copy.'.failed');

                return;
            }

            $disk->put($copy, $masked);
            $disk->delete($copy.'.failed');
        } finally {
            $disk->delete($copy.'.making');
        }
    }

    /**
     * Removes the copy of a resume that is no longer the candidate's, with its markers.
     */
    public function forget(?string $source): void
    {
        if ($source !== null) {
            $copy = self::copyPath($source);
            $this->disk()->delete([$copy, $copy.'.making', $copy.'.failed']);
        }
    }

    /**
     * Who makes the copies on this server: the documents queue 'worker', the page 'after-page' it has been sent when no
     * worker serving that queue has been heard of lately, or the request itself with the 'sync' queue.
     *
     * @return 'worker'|'after-page'|'sync'
     */
    public function maker(): string
    {
        if (config('queue.default') === 'sync') {
            return 'sync';
        }

        $since = now()->subMinutes(QueueHealthService::WORKER_SILENT_MINUTES);

        return collect($this->workers->lastBeats())->contains(fn (?Carbon $beat, string $queues): bool => $beat !== null
            && $beat->gt($since)
            && in_array('documents', explode(',', $queues), true)) ? 'worker' : 'after-page';
    }

    /**
     * Writes a marker holding the time by the app's clock.
     */
    private function writeMarker(string $marker): void
    {
        $this->disk()->put($marker, (string) now()->getTimestamp());
    }

    /**
     * Whether the marker was written within the last minutes; an empty one, written before markers held a time, is not.
     */
    private function isRecent(string $marker, int $minutes): bool
    {
        return $this->disk()->exists($marker) && (int) $this->disk()->get($marker) > now()->subMinutes($minutes)->getTimestamp();
    }

    private function disk(): Filesystem
    {
        return Storage::disk(PrivateFileController::DISK);
    }
}
