<?php

namespace App\Listeners;

use App\Events\HireSeparationUpdated;
use App\Listeners\Concerns\TellsStaff;
use App\Services\Notices\SeparationNotices;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Tells the people concerned that a hire has left, and what HumIQ did with it. Discovered automatically.
 */
class NotifySeparationTeam implements ShouldBeEncrypted, ShouldQueue
{
    use TellsStaff;

    public function __construct(private readonly SeparationNotices $notices) {}

    public function handle(HireSeparationUpdated $event): void
    {
        $this->notices->announce($event);
    }
}
