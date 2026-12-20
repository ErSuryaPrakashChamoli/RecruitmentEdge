<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * The recruiters assigned to a requisition changed (RequisitionService::recruitersChanged). Ids only, after commit.
 */
class RequisitionRecruitersChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    /**
     * @param  list<int>  $addedIds  employee ids
     * @param  list<int>  $removedIds  employee ids
     * @param  int  $changedAt  Unix time, which tells two changes of the same recruiter apart
     */
    public function __construct(
        public readonly int $requisitionId,
        public readonly array $addedIds,
        public readonly array $removedIds,
        public readonly ?int $actorUserId,
        public readonly int $changedAt,
    ) {}
}
