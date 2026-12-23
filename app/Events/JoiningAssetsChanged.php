<?php

namespace App\Events;

use App\Services\Notices\AssetNotices;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Something happened to the assets asked for a new joiner (JoiningAssetService). Ids only, sent after commit.
 *
 * @see AssetNotices
 */
class JoiningAssetsChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public const string RAISED = 'raised';

    public const string CHANGED = 'changed';

    public const string READY = 'ready';

    public const string NOT_READY = 'not_ready';

    public const string GO_AHEAD = 'go_ahead';

    public const string REVOKED = 'revoked';

    public const string DATE_MOVED = 'date_moved';

    public function __construct(public readonly int $requestId, public readonly string $change, public readonly ?int $actorUserId = null) {}
}
