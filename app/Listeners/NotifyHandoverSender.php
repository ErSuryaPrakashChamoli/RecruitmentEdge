<?php

namespace App\Listeners;

use App\Events\HandoverDocumentUploaded;
use App\Listeners\Concerns\TellsStaff;
use App\Services\Integrations\Humiq\HumiqCorrections;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Tells whoever may hand over that the new copies HumIQ asked for are in. Discovered automatically.
 */
class NotifyHandoverSender implements ShouldBeEncrypted, ShouldQueue
{
    use TellsStaff;

    public function __construct(private readonly HumiqCorrections $corrections) {}

    public function handle(HandoverDocumentUploaded $event): void
    {
        $this->corrections->tellWhenReady($event->candidateId, $event->uploadedByUserId);
    }
}
