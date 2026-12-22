<?php

namespace App\Events;

use App\Services\Notices\SeparationNotices;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A separation of a hire was raised (in RMS or HumIQ) or HumIQ moved it on. Ids only, sent after commit.
 *
 * @see SeparationNotices
 */
class HireSeparationUpdated implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public const string RAISED = 'raised';

    public const string APPROVED = 'approved';

    public const string REJECTED = 'rejected';

    public const string NOT_RECEIVED = 'not_received';

    public const string WITHDRAWN = 'withdrawn';

    public const string COMPLETED = 'completed';

    public function __construct(public readonly int $separationId, public readonly string $change, public readonly ?int $actorUserId = null) {}
}
