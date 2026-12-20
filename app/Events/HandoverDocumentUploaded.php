<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A file was added for a candidate whose documents HumIQ's HR sent back: it may be the new copy they wait for.
 */
class HandoverDocumentUploaded implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly int $candidateId,
        public readonly ?int $uploadedByUserId,
    ) {}
}
