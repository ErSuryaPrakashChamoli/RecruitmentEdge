<?php

namespace App\Listeners;

use App\Enums\ApplicationStatus;
use App\Enums\CommunicationChannel;
use App\Events\CommunicationFailed;
use App\Listeners\Concerns\TellsStaff;
use App\Services\Metrics\MetricPeriod;
use App\Services\Notices\StaffNotices;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Tells the recruiter that a candidate did not get a message, so that they correct the address or call. Once a day for
 * one candidate and channel, however many messages failed. Discovered automatically.
 */
class NotifyRecruiterOfFailedMessage implements ShouldBeEncrypted, ShouldQueue
{
    use TellsStaff;

    public function __construct(private readonly StaffNotices $notices) {}

    public function handle(CommunicationFailed $event): void
    {
        $communication = $event->communication;
        $candidate = $communication->candidate;
        $application = $communication->candidateApplication;

        // Nobody has to reach a candidate whose application is over.
        if ($candidate === null || ($application !== null && $application->status !== ApplicationStatus::Active)) {
            return;
        }

        $isEmail = $communication->channel === CommunicationChannel::Email;

        $this->notices->tell(
            [$application?->recruiter?->user ?? $communication->sentBy?->user],
            'Candidates',
            'Message did not reach the candidate',
            ($isEmail ? 'An email' : "A message by {$communication->channel->label()}")." to {$candidate->full_name} was not delivered. Check their ".($isEmail ? 'email address' : 'mobile number').', or call them.',
            'warning',
            $application ?? $communication,
            "communication-failed-{$candidate->id}-{$communication->channel->value}-".MetricPeriod::now()->toDateString(),
        );
    }
}
