<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * An interviewer's feedback was recorded for the first time (InterviewFeedbackService::submit). Ids only, after commit:
 * the rating and the comments stay on the interview.
 */
class InterviewFeedbackSubmitted implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly int $interviewId,
        public readonly int $feedbackId,
        public readonly ?int $actorUserId,
    ) {}
}
