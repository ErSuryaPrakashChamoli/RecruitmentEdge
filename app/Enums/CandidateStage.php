<?php

namespace App\Enums;

/**
 * The canonical pipeline order (Sourced -> ... -> Onboarding Completed). Kept as a fixed enum
 * order rather than a freely configurable list so funnel/conversion analytics stay well-defined —
 * see StageTransitionService, which is the only code path allowed to change an application's
 * stage.
 */
enum CandidateStage: string
{
    case Sourced = 'sourced';
    case ContactAttempted = 'contact_attempted';
    case Connected = 'connected';
    case Interested = 'interested';
    case Screened = 'screened';
    case Shortlisted = 'shortlisted';
    case InterviewScheduled = 'interview_scheduled';
    case Interview1 = 'interview_1';
    case Interview2 = 'interview_2';
    case FinalInterview = 'final_interview';
    case Selected = 'selected';
    case OfferInitiated = 'offer_initiated';
    case OfferReleased = 'offer_released';
    case OfferAccepted = 'offer_accepted';
    case JoiningConfirmed = 'joining_confirmed';
    case Joined = 'joined';
    case DocumentsCompleted = 'documents_completed';
    case OnboardingCompleted = 'onboarding_completed';

    public function label(): string
    {
        return match ($this) {
            self::Sourced => 'Sourced',
            self::ContactAttempted => 'Contact Attempted',
            self::Connected => 'Connected',
            self::Interested => 'Interested',
            self::Screened => 'Screened',
            self::Shortlisted => 'Profile Shortlisted',
            self::InterviewScheduled => 'Interview Scheduled',
            self::Interview1 => 'Interview 1',
            self::Interview2 => 'Interview 2',
            self::FinalInterview => 'Final Interview',
            self::Selected => 'Selected',
            self::OfferInitiated => 'Offer Initiated',
            self::OfferReleased => 'Offer Released',
            self::OfferAccepted => 'Offer Accepted',
            self::JoiningConfirmed => 'Joining Confirmed',
            self::Joined => 'Joined',
            self::DocumentsCompleted => 'Documents Completed',
            self::OnboardingCompleted => 'Onboarding Completed',
        };
    }

    /**
     * Position in the canonical pipeline order, starting at 0. Used by StageTransitionService to
     * decide whether a requested move is forward (allowed) or backward (rejected).
     */
    public function order(): int
    {
        return array_search($this, self::cases(), strict: true);
    }

    /**
     * The candidate is being interviewed: from here a person moves them on only once the interview
     * has its feedback (StageTransitionService::interviewFeedbackBlocker()).
     */
    public function isInterviewStage(): bool
    {
        return in_array($this, [self::InterviewScheduled, self::Interview1, self::Interview2, self::FinalInterview], true);
    }

    /**
     * This stage is one more interview round for a candidate at $current, so the recruiter decides
     * whether it is held. The first round is not: it is what Interview Scheduled was for.
     */
    public function isFurtherRoundAfter(self $current): bool
    {
        return $current->isInterviewStage() && $this->isInterviewStage()
            && ($current !== self::InterviewScheduled || $this->order() > self::Interview1->order());
    }

    /**
     * Reached only after the first interview was scheduled, which waits for the candidate's information form
     * (InformationFormGate): the interview stages and everything after them.
     */
    public function needsInformationForm(): bool
    {
        return $this->order() >= self::InterviewScheduled->order();
    }

    /**
     * The candidate was selected, so the interviews are over.
     */
    public function isAfterInterviews(): bool
    {
        return in_array($this, self::afterInterviews(), true);
    }

    /**
     * @return list<self>
     */
    public static function afterInterviews(): array
    {
        return array_values(array_filter(self::cases(), fn (self $stage): bool => $stage->order() >= self::Selected->order()));
    }

    /**
     * From here on the candidate takes up one of the requisition's openings (RequisitionOpenings).
     */
    public function takesOpening(): bool
    {
        return $this->order() >= self::Selected->order();
    }

    /**
     * The single source of truth for this stage's badge color (Section 32). Rejection/dropout is
     * a separate ApplicationStatus, not a stage, so there is deliberately no "danger" stage here —
     * every stage represents forward progress, just at different levels of confidence.
     */
    public function color(): string
    {
        return match ($this) {
            self::Sourced, self::ContactAttempted, self::Connected => 'gray',
            self::Interested, self::Screened, self::Shortlisted => 'info',
            self::InterviewScheduled, self::Interview1, self::Interview2, self::FinalInterview => 'warning',
            self::OfferInitiated, self::OfferReleased => 'warning',
            self::Selected, self::OfferAccepted, self::JoiningConfirmed, self::Joined,
            self::DocumentsCompleted, self::OnboardingCompleted => 'success',
        };
    }
}
