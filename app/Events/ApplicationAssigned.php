<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A candidate's application was given to a recruiter: reassigned from another one (ApplicationAssignmentService), or
 * started for them by a colleague. Ids only, after commit.
 */
class ApplicationAssigned implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    /**
     * @param  int|null  $previousRecruiterId  null when the application is new
     * @param  int  $assignedAt  Unix time, which tells two assignments to the same recruiter apart
     */
    public function __construct(
        public readonly int $applicationId,
        public readonly ?int $previousRecruiterId,
        public readonly ?int $actorUserId,
        public readonly int $assignedAt,
    ) {}
}
