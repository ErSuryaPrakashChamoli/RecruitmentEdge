<?php

namespace App\Events;

use App\Enums\SalaryApprovalMove;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A salary waits at a level, was approved by the last one, or was sent back (SalaryApprovals, SalaryApprovalService). Ids
 * only, after commit: no compensation in the payload.
 */
class SalaryApprovalMoved implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly int $approvalId,
        public readonly SalaryApprovalMove $move,
        public readonly ?int $actorUserId,
    ) {}
}
