<?php

namespace App\Listeners;

use App\Events\HireSeparationUpdated;
use App\Listeners\Concerns\TellsStaff;
use App\Services\Notices\AssetNotices;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Tells the asset team that a joiner it prepared assets for is leaving, when the last working day moves, and when the
 * person stays after all. Discovered automatically.
 */
class NotifyAssetTeamOfSeparation implements ShouldBeEncrypted, ShouldQueue
{
    use TellsStaff;

    public function __construct(private readonly AssetNotices $notices) {}

    public function handle(HireSeparationUpdated $event): void
    {
        $this->notices->separationChanged($event->separationId, $event->change, $event->actorUserId, $event->previousLastWorkingDay);
    }
}
