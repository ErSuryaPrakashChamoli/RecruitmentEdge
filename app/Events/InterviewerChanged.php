<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * An interview was given to another interviewer at the same time and place (InterviewService::changeInterviewer). It moves
 * from one calendar to the other; the candidate, for whom nothing changed, is not written to.
 */
class InterviewerChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly int $interviewId) {}
}
