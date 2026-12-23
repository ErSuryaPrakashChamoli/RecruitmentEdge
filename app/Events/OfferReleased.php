<?php

namespace App\Events;

use App\Models\Offer;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Fired once an offer moves to Released (OfferService::moveTo(), after commit) — Phase 5 hook for
 * the candidate "offer released" communication.
 */
class OfferReleased implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    /**
     * @param  bool  $emailLink  false when whoever released it sends the candidate the link themselves
     */
    public function __construct(public readonly Offer $offer, public readonly bool $emailLink = true) {}
}
