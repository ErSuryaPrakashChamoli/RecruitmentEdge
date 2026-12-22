<?php

namespace App\Jobs;

use App\Models\Candidate;
use App\Services\MaskedResumes;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Makes the interviewer's copy of a candidate's resume on the `documents` queue (MaskedResumes, ResumeMasker: Ghostscript
 * and Tesseract, a few seconds a page), so that it never runs while a page waits. Ids only; does nothing when the copy of
 * the candidate's current resume is already there.
 */
class PrepareMaskedResumeJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * A lost job must not hold its uniqueness lock forever.
     */
    public int $uniqueFor = 600;

    public function __construct(public readonly int $candidateId)
    {
        $this->onQueue('documents');
    }

    public function uniqueId(): string
    {
        return (string) $this->candidateId;
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(MaskedResumes $resumes): void
    {
        $candidate = Candidate::query()->find($this->candidateId);

        if ($candidate !== null) {
            $resumes->make($candidate);
        }
    }

    /**
     * Nothing to undo or record: the next page that asks for the copy has it made again.
     */
    public function failed(?Throwable $exception): void {}
}
