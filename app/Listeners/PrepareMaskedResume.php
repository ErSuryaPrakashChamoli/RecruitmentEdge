<?php

namespace App\Listeners;

use App\Events\InterviewScheduled;
use App\Services\MaskedResumes;

/**
 * Has the interviewer's copy of the candidate's resume made as soon as an interview is booked, so that it opens at once on
 * the interview's page (MaskedResumes). Discovered automatically — do not also register it.
 */
class PrepareMaskedResume
{
    public function __construct(private readonly MaskedResumes $resumes) {}

    public function handle(InterviewScheduled $event): void
    {
        $candidate = $event->interview->candidateApplication?->candidate;

        if ($candidate !== null) {
            $this->resumes->prepare($candidate);
        }
    }
}
