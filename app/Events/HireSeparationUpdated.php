<?php

namespace App\Events;

use App\Services\Notices\SeparationNotices;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A separation of a hire was raised (in RMS or HumIQ) or HumIQ moved it on. Ids only, sent after commit. DATE_CHANGED
 * (2026-12-23): HumIQ moved the last working day; the new one is on the separation, the one before in
 * $previousLastWorkingDay (Y-m-d). Staff notices leave it alone; it is there for whoever must act on the date, such as
 * the team collecting the person's assets.
 *
 * @see SeparationNotices
 */
class HireSeparationUpdated implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public const string RAISED = 'raised';

    public const string APPROVED = 'approved';

    public const string REJECTED = 'rejected';

    public const string NOT_RECEIVED = 'not_received';

    public const string WITHDRAWN = 'withdrawn';

    public const string COMPLETED = 'completed';

    public const string DATE_CHANGED = 'date_changed';

    public function __construct(
        public readonly int $separationId,
        public readonly string $change,
        public readonly ?int $actorUserId = null,
        public readonly ?string $previousLastWorkingDay = null,
    ) {}
}
