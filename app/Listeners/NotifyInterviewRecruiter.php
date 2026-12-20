<?php

namespace App\Listeners;

use App\Enums\InterviewResult;
use App\Events\InterviewCompleted;
use App\Events\InterviewFeedbackSubmitted;
use App\Listeners\Concerns\TellsStaff;
use App\Models\Interview;
use App\Models\InterviewFeedback;
use App\Services\Notices\StaffNotices;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Tells the recruiter when somebody else recorded an interview's feedback or result, because the next step is theirs.
 * Discovered automatically.
 */
class NotifyInterviewRecruiter implements ShouldBeEncrypted, ShouldQueue
{
    use TellsStaff;

    private const string CATEGORY = 'Interviews';

    public function __construct(private readonly StaffNotices $notices) {}

    /**
     * A rejection has its own notice (NotifyApplicationTeam).
     */
    public function shouldQueue(object $event): bool
    {
        return ! $event instanceof InterviewCompleted || $event->interview->result !== InterviewResult::Rejected;
    }

    public function handleFeedbackSubmitted(InterviewFeedbackSubmitted $event): void
    {
        $interview = Interview::query()->find($event->interviewId);
        $feedback = InterviewFeedback::query()->find($event->feedbackId);

        // Nothing is left to do when the result was recorded straight after the feedback.
        if ($interview === null || $feedback === null || $interview->status->isTerminal()) {
            return;
        }

        $this->tell($interview, 'Interview feedback received', "The feedback for {$this->round($interview)} is in: {$feedback->recommendation->label()}. Record the interview's result to go on.", "interview-feedback-{$feedback->id}", $event->actorUserId);
    }

    public function handleCompleted(InterviewCompleted $event): void
    {
        if ($event->interview->result !== null) {
            $this->tell($event->interview, 'Interview result recorded', "The result of {$this->round($event->interview)} is: {$event->interview->result->label()}.", "interview-result-{$event->interview->id}", $event->actor?->user?->id);
        }
    }

    private function round(Interview $interview): string
    {
        return "round {$interview->round_number} with {$interview->candidateApplication->candidate->full_name}";
    }

    private function tell(Interview $interview, string $title, string $body, string $key, ?int $actorUserId): void
    {
        $this->notices->tell([$interview->candidateApplication->recruiter?->user], self::CATEGORY, $title, $body, 'info', $interview, $key, $actorUserId);
    }
}
