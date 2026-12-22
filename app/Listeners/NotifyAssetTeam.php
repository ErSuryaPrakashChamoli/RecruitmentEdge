<?php

namespace App\Listeners;

use App\Events\JoiningAssetsChanged;
use App\Listeners\Concerns\TellsStaff;
use App\Services\Notices\AssetNotices;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Tells the asset team, or the recruiter, what changed about a new joiner's assets. Discovered automatically.
 */
class NotifyAssetTeam implements ShouldBeEncrypted, ShouldQueue
{
    use TellsStaff;

    public function __construct(private readonly AssetNotices $notices) {}

    public function handle(JoiningAssetsChanged $event): void
    {
        $this->notices->changed($event->requestId, $event->change, $event->actorUserId);
    }
}
