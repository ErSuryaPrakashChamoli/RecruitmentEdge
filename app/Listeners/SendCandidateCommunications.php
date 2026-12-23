<?php

namespace App\Listeners;

use App\Enums\InterviewStatus;
use App\Enums\OfferStatus;
use App\Events\CandidateAppliedOnline;
use App\Events\InterviewCancelled;
use App\Events\InterviewRescheduled;
use App\Events\InterviewScheduled;
use App\Events\OfferReleased;
use App\Events\OfferRevisionReleased;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Models\Interview;
use App\Models\Offer;
use App\Services\Communication\CommunicationService;
use App\Services\Communication\MessageContext;
use App\Services\NotificationDispatchService;
use App\Services\OfferResponseService;
use DomainException;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Event-driven candidate communications (Phase 5E). Each domain event sends the active template
 * for its purpose on every channel that has one (inactive/missing templates are skipped), with a
 * stable idempotency key so a replayed event or a retried listener never sends twice:
 *
 * - one confirmation per interview (self-scheduled bookings also go through
 *   InterviewService::schedule(), so they are covered here — no second path);
 * - one reschedule notice per new interview time;
 * - one cancellation, one offer-released and one application-received message;
 * - the link to read and answer an offer, each time its terms are released. It needs no template: without it the
 *   candidate cannot answer (OfferResponseService).
 *
 * Queued on the communications queue so domain requests never wait on rendering. Discovered
 * automatically — do not also register it.
 */
class SendCandidateCommunications implements ShouldBeEncrypted, ShouldQueue
{
    public string $queue = 'communications';

    /**
     * Phase 8.7 (D8.7-003/004): internal writes retry 3 times with backoff, never immediately.
     */
    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 60];

    /**
     * Phase 8.7 (D8.7-013): an exhausted listener is recorded — event and ids only, never content.
     */
    public function failed(object $event, Throwable $exception): void
    {
        Log::error('queue.listener_failed', ['listener' => static::class, 'event' => $event::class, 'error' => $exception::class]);
    }

    /**
     * Template keys this listener already sends automatically. Automation rules may not send them
     * too (AutomationRuleValidator), so a candidate never gets the same message twice.
     *
     * @var array<int, string>
     */
    public const array TEMPLATE_KEYS = ['interview_scheduled', 'interview_rescheduled', 'interview_cancelled', 'offer_released', 'application_received'];

    public function __construct(
        private readonly CommunicationService $communications,
        private readonly NotificationDispatchService $notifications,
        private readonly OfferResponseService $offerResponses,
    ) {}

    public function handleInterviewScheduled(InterviewScheduled $event): void
    {
        // Phase 8.7 (SEC-87-04, D8.7-024): the interview is re-read when the listener runs; an
        // interview already cancelled or no longer scheduled is not announced.
        if (! $this->interviewStillScheduled($event->interview)) {
            return;
        }

        $this->communications->sendAutomatic('interview_scheduled', MessageContext::forInterview($event->interview), "interview.scheduled:{$event->interview->id}");
    }

    public function handleInterviewRescheduled(InterviewRescheduled $event): void
    {
        $interview = $event->interview;

        if (! $this->interviewStillScheduled($interview)) {
            return;
        }

        $this->communications->sendAutomatic('interview_rescheduled', MessageContext::forInterview($interview), "interview.rescheduled:{$interview->id}:{$interview->scheduled_at->timestamp}:".($event->rescheduledAt ?? 0));
    }

    public function handleInterviewCancelled(InterviewCancelled $event): void
    {
        // Phase 8.3: an interview cancelled because the application closed is not announced on its
        // own — what the candidate hears about a rejection or dropout is a communication-policy
        // decision (automation rules on the stage change), never an automatic side effect.
        if ($event->cause !== null || $event->interview->status !== InterviewStatus::Cancelled) {
            return;
        }

        $this->communications->sendAutomatic('interview_cancelled', MessageContext::forInterview($event->interview), "interview.cancelled:{$event->interview->id}");
    }

    public function handleOfferReleased(OfferReleased $event): void
    {
        // A withdrawn (or already decided) offer is not announced as released.
        if ($event->offer->status !== OfferStatus::Released) {
            return;
        }

        $application = $event->offer->candidateApplication;

        $this->communications->sendAutomatic('offer_released', new MessageContext($application->candidate, $application, offer: $event->offer), "offer.released:{$event->offer->id}");

        // The recruiter may send the link themselves, copied from the offer.
        if ($event->emailLink) {
            $this->sendOfferLink($event->offer);
        }
    }

    /**
     * New terms need a new answer: the candidate gets the link again.
     */
    public function handleOfferRevisionReleased(OfferRevisionReleased $event): void
    {
        $offer = Offer::query()->find($event->offerId);

        if ($offer?->status === OfferStatus::Released && $event->emailLink) {
            $this->sendOfferLink($offer);
        }
    }

    public function handleAppliedOnline(CandidateAppliedOnline $event): void
    {
        $application = $event->application->loadMissing('candidate', 'requisition', 'recruiter.user');

        $this->communications->sendAutomatic('application_received', new MessageContext($application->candidate, $application), "application.received:{$application->id}");

        $this->notifications->alert(
            $application->recruiter?->user,
            'Recruitment',
            'New online application',
            "{$application->candidate->full_name} applied for {$application->requisition?->code} through the career site.",
            'info',
            CandidateApplicationResource::getUrl('view', ['record' => $application]),
            "online-application-{$application->id}",
        );
    }

    /**
     * Without an email address there is nothing to retry: the offer page and the stage dialog tell the recruiter.
     */
    private function sendOfferLink(Offer $offer): void
    {
        try {
            $this->offerResponses->sendLink($offer);
        } catch (DomainException $e) {
            Log::info('offer.link_not_sent', ['offer_id' => $offer->id, 'reason' => $e->getMessage()]);
        }
    }

    private function interviewStillScheduled(Interview $interview): bool
    {
        return in_array($interview->status, [InterviewStatus::Scheduled, InterviewStatus::Confirmed, InterviewStatus::Rescheduled, InterviewStatus::Pending], true);
    }
}
