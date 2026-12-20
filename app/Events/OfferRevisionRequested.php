<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Revised terms of a released offer wait for someone who may release them (OfferService::requestRevision). Ids only,
 * after commit: no compensation in the payload.
 */
class OfferRevisionRequested implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly int $offerId,
        public readonly int $revisionId,
        public readonly ?int $actorUserId,
    ) {}
}
