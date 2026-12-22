<?php

namespace App\Console\Commands;

use App\Enums\ApplicationStatus;
use App\Enums\AssetRequestStatus;
use App\Enums\CandidateStage;
use App\Enums\FollowupStatus;
use App\Enums\InformationSheetStatus;
use App\Enums\InterviewStatus;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\InformationSheets\InformationSheetResource;
use App\Filament\Resources\Interviews\InterviewResource;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\RecruitmentFollowups\RecruitmentFollowupResource;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Models\CandidateApplication;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateJoining;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\JoiningAssetRequest;
use App\Models\Offer;
use App\Models\RecruitmentFollowup;
use App\Models\RecruitmentRequisition;
use App\Models\RecruitmentSetting;
use App\Models\User;
use App\Services\Automation\AutomationRuleService;
use App\Services\Metrics\MetricPeriod;
use App\Services\Notices\AssetNotices;
use App\Services\Notices\DailySummary;
use App\Services\Notices\LateReminders;
use App\Services\Notices\StaffAudience;
use App\Services\NotificationDispatchService;
use App\Services\PerformanceEngine;
use App\Services\RecruitmentAnalyticsService;
use App\Services\RecruitmentSlaService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Threshold/time-driven proactive alerts (Section 40) that have no single triggering write —
 * vacancy ageing, requisitions past their closing date, SLA breaches, follow-up/interview/joining reminders, offer expiry, joiner
 * escalations, and recruiter/team underperformance. Every check reuses an existing service/query
 * rather than recomputing its own business rule, and every send goes through
 * NotificationDispatchService with a dedupe key so repeated runs never duplicate a notification.
 *
 * A situation that lasts is told once, when it begins: its key names the record and the date or stage it is about, not
 * today. What is still open after that is counted each working morning in one daily summary (DailySummary). Only what
 * runs out within days (an offer about to expire, an interview without feedback) is repeated daily. Scheduled hourly in
 * routes/console.php; where that does not run, LateReminders runs it.
 */
#[Signature('notifications:dispatch-alerts')]
#[Description('Scan for SLA breaches, ageing vacancies, requisitions past their closing date, due follow-ups, upcoming interviews/joinings, expiring offers, and underperformance, and raise persistent notifications for them')]
class DispatchRecruitmentAlerts extends Command
{
    /**
     * How many days the interviewer is reminded of missing feedback before the recruiter is asked.
     */
    private const int FEEDBACK_REMINDER_DAYS = 3;

    /**
     * For how many days after that the recruiter may still be asked, so that old interviews are not brought up all at once.
     */
    private const int FEEDBACK_ESCALATION_DAYS = 7;

    public function handle(
        NotificationDispatchService $notifications,
        RecruitmentAnalyticsService $analytics,
        RecruitmentSlaService $sla,
        PerformanceEngine $performance,
        AutomationRuleService $automationRules,
        StaffAudience $audience,
        DailySummary $dailySummary,
        LateReminders $lateReminders,
        AssetNotices $assetNotices,
    ): int {
        $checks = [
            'vacancy_ageing' => fn () => $this->checkVacancyAgeing($notifications, $analytics),
            'requisition_closing_date' => fn () => $this->checkRequisitionsPastClosingDate($notifications, $audience),
            'open_sla_breaches' => fn () => $this->checkOpenSlaBreaches($notifications, $sla),
            'pipeline_stage_sla' => fn () => $this->checkPipelineStageSlaBreaches($notifications, $sla),
            'selected_without_offer' => fn () => $this->checkSelectedWithoutOffer($notifications),
            'followups_due' => fn () => $this->checkFollowupsDue($notifications),
            'interviews_tomorrow' => fn () => $this->checkInterviewsTomorrow($notifications),
            'unconfirmed_interviews' => fn () => $this->checkUnconfirmedInterviews($notifications),
            'interview_feedback_pending' => fn () => $this->checkInterviewFeedbackPending($notifications, $audience),
            'offers_nearing_expiry' => fn () => $this->checkOffersNearingExpiry($notifications),
            'joining_tomorrow' => fn () => $this->checkJoiningTomorrow($notifications),
            'joining_reminder' => fn () => $this->checkJoiningReminder($notifications),
            'joining_risk' => fn () => $this->checkJoiningRisk($notifications),
            'joiner_did_not_join' => fn () => $this->checkJoinerDidNotJoin($notifications),
            'joiner_assets' => fn () => $this->checkJoinerAssets($assetNotices),
            'information_form_expired' => fn () => $this->checkExpiredInformationForms($notifications),
            'performance' => fn () => $this->checkRecruiterAndTeamPerformance($notifications, $performance),
            'daily_summary' => fn () => $dailySummary->send(),
        ];

        // Phase 6: a check whose job an Active template-based automation rule now does is skipped,
        // so the same situation never raises both the built-in alert and the rule's notification.
        $superseded = $automationRules->supersededAlertChecks();
        $sent = 0;

        foreach ($checks as $key => $check) {
            if (in_array($key, $superseded, true)) {
                $this->line("Skipped {$key}: handled by an active automation rule.");

                continue;
            }

            // Phase 8.7 (D8.7-011): one failing check never stops the others.
            try {
                $sent += $check();
            } catch (Throwable $e) {
                report($e);
                $this->error("Check {$key} failed; the others still ran.");
            }
        }

        $lateReminders->recordRun();
        $this->info("Dispatched {$sent} recruitment alert(s).");

        return self::SUCCESS;
    }

    private function checkVacancyAgeing(NotificationDispatchService $notifications, RecruitmentAnalyticsService $analytics): int
    {
        $count = 0;

        foreach ($analytics->vacancyAgeing() as $row) {
            if (! $row['is_overdue']) {
                continue;
            }

            $requisition = $row['requisition'];
            $owner = $requisition->manager ?? $requisition->createdBy;

            $notifications->alert(
                $owner?->user,
                'Recruitment',
                'Vacancy ageing exceeded',
                "{$requisition->code} has been open for {$row['ageing_days']} days.",
                'warning',
                RecruitmentRequisitionResource::getUrl('edit', ['record' => $requisition]),
                "vacancy-ageing-{$requisition->id}",
            );
            $count++;
        }

        return $count;
    }

    /**
     * Tells every administrator (a requisitions.approve holder who may see it), and the recruiters
     * and managers named on it, that an Open requisition is past its closing date and whom it was
     * given to. Whoever may edit it is asked to act; the others are asked to go to their manager.
     * Keyed on the closing date itself: told once, and again only if the date is moved and passes
     * again. Until then it stays marked on the requisitions list, its menu badge and the Action Center.
     */
    private function checkRequisitionsPastClosingDate(NotificationDispatchService $notifications, StaffAudience $audience): int
    {
        $count = 0;
        $administrators = null;

        $requisitions = RecruitmentRequisition::query()
            ->pastClosingDate()
            ->with('designation', 'recruiters')
            ->lazyById(500);

        foreach ($requisitions as $requisition) {
            $administrators ??= $audience->withPermission('requisitions.approve');

            $recruiters = $requisition->recruiters->map(fn (Employee $recruiter): string => $recruiter->fullName())->join(', ', ' and ');
            $position = $requisition->designation !== null ? "{$requisition->code} ({$requisition->designation->name})" : $requisition->code;
            $assignment = $recruiters !== '' ? "given to {$recruiters}" : 'with no recruiter assigned';

            $involved = Employee::query()
                ->whereKey($requisition->involvedEmployeeIds())
                ->with('user')
                ->get()
                ->map(fn (Employee $employee): ?User => $employee->user)
                ->filter(fn (?User $user): bool => $user !== null && $user->can('view', $requisition));

            $recipients = $administrators
                ->filter(fn (User $user): bool => $user->can('approve', $requisition))
                ->merge($involved)
                ->unique('id');

            foreach ($recipients as $recipient) {
                $mayEdit = $recipient->can('update', $requisition);

                $notifications->alert(
                    $recipient,
                    'Recruitment',
                    'Requisition past its closing date',
                    "{$position}, {$assignment}, was due to close on {$requisition->closing_date->format('d M Y')} and is still open. "
                        .($mayEdit ? 'Extend the closing date, put it on hold or close it.' : 'Ask your manager to extend the closing date, put it on hold or close it.'),
                    'danger',
                    RecruitmentRequisitionResource::getUrl($mayEdit ? 'edit' : 'view', ['record' => $requisition]),
                    "requisition-past-closing-{$requisition->id}-{$requisition->closing_date->toDateString()}",
                );
                $count++;
            }
        }

        return $count;
    }

    private function checkOpenSlaBreaches(NotificationDispatchService $notifications, RecruitmentSlaService $sla): int
    {
        // Phase 8.9 (P89-PERF-004): streamed one page of breaches at a time.
        return $sla->eachOpenBreach(function (array $breach) use ($notifications): void {
            /** @var CandidateApplication $application */
            $application = $breach['application'];

            $notifications->alert(
                $application->recruiter?->user,
                'Recruitment',
                'Candidate stuck at stage beyond SLA',
                "{$application->candidate->full_name} has been at \"{$breach['leg_label']}\" for {$breach['days_open']} days (target {$breach['target_days']}).",
                'warning',
                CandidateApplicationResource::getUrl('view', ['record' => $application]),
                self::stageOverdueKey($application),
            );
        });
    }

    /**
     * Configured pipeline stages carry their own SLA (Phase 4 Stage Builder), next to the setting-driven legs above. Both
     * share one key, so a candidate who is late by both is one notice for that stage.
     */
    private function checkPipelineStageSlaBreaches(NotificationDispatchService $notifications, RecruitmentSlaService $sla): int
    {
        return $sla->eachOpenPipelineStageBreach(function (array $breach) use ($notifications): void {
            /** @var CandidateApplication $application */
            $application = $breach['application'];

            $notifications->alert(
                $application->recruiter?->user,
                'Recruitment',
                'Stage SLA breached',
                "{$application->candidate->full_name} has been at \"{$breach['stage_name']}\" for {$breach['hours_open']} hours (SLA {$breach['target_hours']} hours).",
                'warning',
                CandidateApplicationResource::getUrl('view', ['record' => $application]),
                self::stageOverdueKey($application),
            );
        });
    }

    private static function stageOverdueKey(CandidateApplication $application): string
    {
        return "stage-overdue-{$application->id}-{$application->current_stage->value}-".($application->pipeline_stage_id ?? 0);
    }

    private function checkSelectedWithoutOffer(NotificationDispatchService $notifications): int
    {
        $thresholdHours = (int) RecruitmentSetting::get('notification_selected_no_offer_hours', 24);
        $count = 0;

        $applications = CandidateApplication::query()
            ->where('current_stage', CandidateStage::Selected)
            ->where('last_activity_at', '<=', now()->subHours($thresholdHours))
            ->whereDoesntHave('offers', fn ($q) => $q->whereNot('status', OfferStatus::Withdrawn))
            ->with('candidate', 'recruiter')
            ->lazyById(500);

        foreach ($applications as $application) {
            $notifications->alert(
                $application->recruiter?->user,
                'Offers',
                'Candidate selected but offer pending',
                "{$application->candidate->full_name} was selected but has no offer yet.",
                'warning',
                CandidateApplicationResource::getUrl('view', ['record' => $application]),
                "selected-no-offer-{$application->id}",
            );
            $count++;
        }

        return $count;
    }

    /**
     * Pending follow-ups remind their owner (the follow-up's recruiter) on the day they are due, and once more when that
     * day has passed.
     */
    private function checkFollowupsDue(NotificationDispatchService $notifications): int
    {
        $count = 0;

        $followups = RecruitmentFollowup::query()
            ->where('status', FollowupStatus::Pending)
            ->where('followup_date', '<=', MetricPeriod::now()->endOfDay())
            ->with('candidateApplication.candidate', 'recruiter.user')
            ->lazyById(500);

        foreach ($followups as $followup) {
            $isOverdue = $followup->followup_date->toDateString() < MetricPeriod::now()->toDateString();
            $candidateName = $followup->candidateApplication?->candidate?->full_name ?? 'a candidate';

            $notifications->alert(
                $followup->recruiter?->user,
                'Follow-ups',
                $isOverdue ? 'Follow-up overdue' : 'Follow-up due today',
                $isOverdue
                    ? "Your follow-up with {$candidateName} was due on {$followup->followup_date->format('d M Y')} and is still pending."
                    : "Follow up with {$candidateName} today at {$followup->followup_date->format('h:i A')}.",
                $isOverdue ? 'danger' : 'warning',
                RecruitmentFollowupResource::getUrl('index', ['filters' => ['status' => ['value' => FollowupStatus::Pending->value]]]),
                ($isOverdue ? 'followup-overdue-' : 'followup-due-')."{$followup->id}-{$followup->followup_date->toDateString()}",
            );
            $count++;
        }

        return $count;
    }

    /**
     * Reminds both the interviewer and the owning recruiter (one shared dedupe key, so a recruiter
     * who is also the interviewer gets it once). Includes Rescheduled interviews.
     */
    private function checkInterviewsTomorrow(NotificationDispatchService $notifications): int
    {
        $tomorrow = MetricPeriod::now()->addDay()->toDateString();
        $count = 0;

        $interviews = Interview::query()
            ->whereIn('status', [...InterviewStatus::unconfirmed(), InterviewStatus::Confirmed])
            ->whereDate('scheduled_at', $tomorrow)
            ->with('candidateApplication.candidate', 'candidateApplication.recruiter.user', 'interviewer.user')
            ->lazyById(500);

        foreach ($interviews as $interview) {
            $recipients = collect([$interview->interviewer?->user, $interview->candidateApplication->recruiter?->user])
                ->filter()
                ->unique('id');

            foreach ($recipients as $recipient) {
                $notifications->alert(
                    $recipient,
                    'Interviews',
                    'Interview tomorrow',
                    "Interview with {$interview->candidateApplication->candidate->full_name} at {$interview->scheduled_at->format('h:i A')} tomorrow.",
                    'info',
                    $recipient->can('view', $interview) ? InterviewResource::getUrl('view', ['record' => $interview]) : null,
                    "interview-tomorrow-{$interview->id}-".MetricPeriod::now()->toDateString(),
                );
                $count++;
            }
        }

        return $count;
    }

    /**
     * Scheduled/Rescheduled interviews within the next 48 hours that nobody has confirmed yet.
     */
    private function checkUnconfirmedInterviews(NotificationDispatchService $notifications): int
    {
        $count = 0;

        $interviews = Interview::query()
            ->whereIn('status', InterviewStatus::unconfirmed())
            ->whereBetween('scheduled_at', [now(), now()->addHours(48)])
            ->with('candidateApplication.candidate', 'candidateApplication.recruiter.user')
            ->lazyById(500);

        foreach ($interviews as $interview) {
            $notifications->alert(
                $interview->candidateApplication->recruiter?->user,
                'Interviews',
                'Interview not yet confirmed',
                "{$interview->candidateApplication->candidate->full_name}'s interview on {$interview->scheduled_at->format('d M, h:i A')} is not confirmed yet.",
                'warning',
                InterviewResource::getUrl('edit', ['record' => $interview]),
                "interview-unconfirmed-{$interview->id}-{$interview->scheduled_at->getTimestamp()}",
            );
            $count++;
        }

        return $count;
    }

    /**
     * Reminds the interviewer on each of the first days after the threshold, then asks the recruiter once to go after the
     * feedback: nobody but the interviewer can give it, and the candidate cannot go on without it. An interviewer who
     * cannot sign in will never give it, so there the recruiter is asked at once to give the interview to somebody else.
     * Anything older is only counted in the daily summary.
     */
    private function checkInterviewFeedbackPending(NotificationDispatchService $notifications, StaffAudience $audience): int
    {
        $thresholdHours = (int) RecruitmentSetting::get('notification_feedback_pending_hours', 24);
        $remindUntil = now()->subHours($thresholdHours)->subDays(self::FEEDBACK_REMINDER_DAYS);
        $count = 0;

        $interviews = Interview::query()
            ->awaitingFeedback()
            ->where('scheduled_at', '<=', now()->subHours($thresholdHours))
            ->where('scheduled_at', '>', $remindUntil->copy()->subDays(self::FEEDBACK_ESCALATION_DAYS))
            ->whereHas('candidateApplication', fn (Builder $application) => $application->where('status', ApplicationStatus::Active))
            ->with('candidateApplication.candidate', 'candidateApplication.recruiter.user', 'interviewer.user')
            ->lazyById(500);

        foreach ($interviews as $interview) {
            $name = $interview->candidateApplication->candidate->full_name;
            $heldOn = $interview->scheduled_at->format('d M Y, h:i A');
            $interviewer = $interview->interviewer?->user;
            $canGiveIt = $interviewer !== null && $audience->isHere($interviewer);
            $isInterviewersTurn = $canGiveIt && $interview->scheduled_at->greaterThan($remindUntil);
            $recipient = $isInterviewersTurn ? $interviewer : $interview->candidateApplication->recruiter?->user;

            $notifications->alert(
                $recipient,
                'Interviews',
                'Interview feedback pending',
                match (true) {
                    $isInterviewersTurn => "Please add your feedback for {$name}, interviewed on {$heldOn}. Only you can give it, and the candidate cannot go on without it.",
                    $canGiveIt => "{$interview->interviewer?->fullName()} has not given feedback for {$name}, interviewed on {$heldOn}. Only they can give it: ask them, or give the interview to somebody else with \"Reschedule\". The candidate cannot go on without it.",
                    default => "{$interview->interviewer?->fullName()} cannot sign in, so nobody can give the feedback for {$name}, interviewed on {$heldOn}. Give the interview to somebody else with \"Reschedule\": the candidate cannot go on without it.",
                },
                'warning',
                match (true) {
                    $isInterviewersTurn => InterviewResource::getUrl('view', ['record' => $interview, 'action' => 'addFeedback']),
                    (bool) $recipient?->can('view', $interview) => InterviewResource::getUrl('view', ['record' => $interview]),
                    default => null,
                },
                "feedback-pending-{$interview->id}-".($isInterviewersTurn ? MetricPeriod::now()->toDateString() : 'recruiter'),
            );
            $count++;
        }

        return $count;
    }

    private function checkOffersNearingExpiry(NotificationDispatchService $notifications): int
    {
        $warningDays = (int) RecruitmentSetting::get('notification_offer_expiry_warning_days', 2);
        $count = 0;

        $offers = Offer::query()
            ->where('status', OfferStatus::Released)
            ->whereNotNull('offer_expiry')
            ->whereBetween('offer_expiry', [MetricPeriod::now()->toDateString(), MetricPeriod::now()->addDays($warningDays)->toDateString()])
            ->with('candidateApplication.candidate', 'candidateApplication.recruiter')
            ->lazyById(500);

        foreach ($offers as $offer) {
            $application = $offer->candidateApplication;

            $notifications->alert(
                $application->recruiter?->user,
                'Offers',
                'Offer nearing expiry',
                "{$application->candidate->full_name}'s offer expires on {$offer->offer_expiry->format('d M Y')}.",
                'warning',
                OfferResource::getUrl('edit', ['record' => $offer]),
                "offer-expiry-{$offer->id}-".MetricPeriod::now()->toDateString(),
            );
            $count++;
        }

        return $count;
    }

    private function checkJoiningTomorrow(NotificationDispatchService $notifications): int
    {
        $tomorrow = MetricPeriod::now()->addDay()->toDateString();
        $count = 0;

        $joinings = CandidateJoining::query()
            ->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed])
            ->whereDate('expected_doj', $tomorrow)
            ->with('candidateApplication.candidate', 'candidateApplication.recruiter', 'assetRequest')
            ->lazyById(500);

        foreach ($joinings as $joining) {
            $application = $joining->candidateApplication;

            $notifications->alert(
                $application->recruiter?->user,
                'Joining',
                'Joining tomorrow',
                "{$application->candidate->full_name} is expected to join tomorrow."
                    .($joining->assetRequest?->holdsJoining() === true ? ' The asset team has not said the assets are ready yet.' : ''),
                'info',
                CandidateJoiningResource::getUrl('edit', ['record' => $joining]),
                "joining-tomorrow-{$joining->id}-".MetricPeriod::now()->toDateString(),
            );
            $count++;
        }

        return $count;
    }

    /**
     * Reminds the recruiter `joining_reminder_days` days before the expected DOJ (keyed on the DOJ
     * itself, so moving the date re-arms the reminder).
     */
    private function checkJoiningReminder(NotificationDispatchService $notifications): int
    {
        $reminderDays = (int) RecruitmentSetting::get('joining_reminder_days', 2);
        $count = 0;

        if ($reminderDays < 1) {
            return 0;
        }

        $joinings = CandidateJoining::query()
            ->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed])
            ->whereDate('expected_doj', MetricPeriod::now()->addDays($reminderDays)->toDateString())
            ->with('candidateApplication.candidate', 'candidateApplication.recruiter.user')
            ->lazyById(500);

        foreach ($joinings as $joining) {
            $application = $joining->candidateApplication;

            $notifications->alert(
                $application->recruiter?->user,
                'Joining',
                'Joining reminder',
                "{$application->candidate->full_name} is expected to join in {$reminderDays} days ({$joining->expected_doj->format('d M Y')}).",
                'info',
                CandidateJoiningResource::getUrl('edit', ['record' => $joining]),
                "joining-reminder-{$joining->id}-{$joining->expected_doj->toDateString()}",
            );
            $count++;
        }

        return $count;
    }

    /**
     * Owner, 2026-12-23: the asset team is reminded each day once a joiner whose assets are not ready joins within
     * `joining_reminder_days` (at least tomorrow), and told once when the date it gave for them has passed.
     */
    private function checkJoinerAssets(AssetNotices $assetNotices): int
    {
        $today = MetricPeriod::now()->toDateString();
        $until = MetricPeriod::now()->addDays(max(1, (int) RecruitmentSetting::get('joining_reminder_days', 2)))->toDateString();
        $count = 0;

        $waiting = JoiningAssetRequest::query()
            ->whereIn('status', AssetRequestStatus::waitingValues())
            ->whereHas('joining', fn (Builder $joining): Builder => $joining
                ->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed])
                ->whereDate('expected_doj', '>=', $today))
            ->with(AssetNotices::RELATIONS)
            ->lazyById(500);

        foreach ($waiting as $request) {
            $joinsOn = $request->joining->expected_doj->toDateString();

            if ($joinsOn <= $until) {
                $assetNotices->dueSoon($request, $today);
                $count++;
            } elseif ($request->status === AssetRequestStatus::NotReady && $request->ready_expected_on !== null && $request->ready_expected_on->toDateString() < $today) {
                $assetNotices->pastPromisedDate($request);
                $count++;
            }
        }

        return $count;
    }

    private function checkJoiningRisk(NotificationDispatchService $notifications): int
    {
        $count = 0;

        $joinings = CandidateJoining::query()
            ->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed])
            ->with('candidateApplication.candidate', 'candidateApplication.recruiter')
            ->lazyById(500);

        foreach ($joinings as $joining) {
            // Once the date has passed it is no longer at risk: checkJoinerDidNotJoin() tells that.
            if ($joining->riskLevel() !== 'red' || $joining->expected_doj->toDateString() < MetricPeriod::now()->toDateString()) {
                continue;
            }

            $application = $joining->candidateApplication;

            $notifications->alert(
                $application->recruiter?->user,
                'Joining',
                'Joining at risk',
                "{$application->candidate->full_name}'s joining (expected {$joining->expected_doj->format('d M Y')}) is at risk — no confirmation yet.",
                'danger',
                CandidateJoiningResource::getUrl('edit', ['record' => $joining]),
                "joining-risk-{$joining->id}-{$joining->expected_doj->toDateString()}",
            );
            $count++;
        }

        return $count;
    }

    /**
     * Notifies the recruiter for every Expected/Confirmed joiner past their DOJ, and escalates a
     * Confirmed one (the candidate said they'd come) to the recruiter's manager.
     */
    private function checkJoinerDidNotJoin(NotificationDispatchService $notifications): int
    {
        $count = 0;

        $joinings = CandidateJoining::query()
            ->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed])
            ->where('expected_doj', '<', MetricPeriod::now()->toDateString())
            ->with('candidateApplication.candidate', 'candidateApplication.recruiter.reportsTo.user')
            ->lazyById(500);

        foreach ($joinings as $joining) {
            $application = $joining->candidateApplication;
            $url = CandidateJoiningResource::getUrl('edit', ['record' => $joining]);

            $notifications->alert(
                $application->recruiter?->user,
                'Joining',
                'Expected joiner did not join',
                "{$application->candidate->full_name} did not join by the expected date ({$joining->expected_doj->format('d M Y')}).",
                'danger',
                $url,
                "joiner-overdue-{$joining->id}-{$joining->expected_doj->toDateString()}",
            );
            $count++;

            if ($joining->status !== JoiningStatus::Confirmed) {
                continue;
            }

            $recruiterName = $application->recruiter?->fullName() ?? 'unassigned';

            $notifications->alert(
                $application->recruiter?->reportsTo?->user,
                'Joining',
                'Confirmed joiner did not join',
                "{$application->candidate->full_name} confirmed joining for {$joining->expected_doj->format('d M Y')} but has not joined (recruiter: {$recruiterName}).",
                'danger',
                $url,
                "joiner-overdue-escalation-{$joining->id}-{$joining->expected_doj->toDateString()}",
            );
            $count++;
        }

        return $count;
    }

    /**
     * The link to the information form works for a day. When it ran out unused the recruiter is told once, so that they
     * send it again; not when a newer link went to the same number.
     */
    private function checkExpiredInformationForms(NotificationDispatchService $notifications): int
    {
        $count = 0;

        $sheets = CandidateInformationSheet::query()
            ->withStatus(InformationSheetStatus::Expired)
            ->whereNotNull('sent_at')
            ->where('expires_at', '>', now()->subDays(2))
            ->with('recruiter.user')
            ->lazyById(500);

        foreach ($sheets as $sheet) {
            $isReplaced = $sheet->mobile !== null && CandidateInformationSheet::query()
                ->where('recruiter_id', $sheet->recruiter_id)
                ->where('mobile', $sheet->mobile)
                ->whereKeyNot($sheet->id)
                ->where('created_at', '>', $sheet->sent_at)
                ->exists();

            if ($isReplaced) {
                continue;
            }

            $notifications->alert(
                $sheet->recruiter?->user,
                'Candidates',
                'Information form not filled in',
                ($sheet->full_name ?? 'A candidate').' did not fill in the information form before its link ran out. Send the link again, or call them.',
                'warning',
                InformationSheetResource::getUrl('view', ['record' => $sheet]),
                "information-form-expired-{$sheet->id}-{$sheet->expires_at->getTimestamp()}",
            );
            $count++;
        }

        return $count;
    }

    /**
     * Month-to-date composite performance score (PerformanceEngine::compositeScoreFor(), which
     * prorates targets to the period) per active recruiter: below the shortfall threshold alerts the
     * recruiter, below the critical threshold also escalates to their manager. Then, per manager,
     * the average score of their scored direct reports below the shortfall threshold raises a
     * team-level alert. Recruiters with no resolvable targets (null score) are skipped entirely. Told once a week: the
     * score moves slowly, and the dashboard shows it every day.
     */
    private function checkRecruiterAndTeamPerformance(NotificationDispatchService $notifications, PerformanceEngine $performance): int
    {
        $shortfallPercent = (int) RecruitmentSetting::get('notification_recruiter_shortfall_percent', 70);
        $criticalPercent = (int) RecruitmentSetting::get('notification_recruiter_critical_shortfall_percent', 50);
        $start = MetricPeriod::now()->startOfMonth();
        $end = MetricPeriod::now()->endOfDay();
        $week = MetricPeriod::now()->format('o-\\WW');
        $count = 0;

        /** @var Collection<int, array{recruiter: Employee, score: float}> $scored */
        $scored = collect();

        foreach ($performance->activeRecruitersQuery()->with('user', 'reportsTo.user')->get() as $recruiter) {
            $score = $performance->compositeScoreFor($recruiter, $start, $end);

            if ($score === null) {
                continue;
            }

            $scored->push(['recruiter' => $recruiter, 'score' => $score]);

            if ($score >= $shortfallPercent) {
                continue;
            }

            $isCritical = $score < $criticalPercent;
            $message = "{$recruiter->fullName()} is at {$score}% month-to-date performance score (threshold {$shortfallPercent}%).";

            $notifications->alert(
                $recruiter->user,
                'Performance',
                $isCritical ? 'Recruiter significantly below target' : 'Recruiter below target',
                $message,
                $isCritical ? 'danger' : 'warning',
                null,
                'below-target-'.($isCritical ? 'critical-' : '')."{$recruiter->id}-{$week}",
            );
            $count++;

            if ($isCritical) {
                $notifications->alert(
                    $recruiter->reportsTo?->user,
                    'Performance',
                    'Team member significantly below target',
                    $message,
                    'danger',
                    null,
                    "below-target-escalation-{$recruiter->id}-{$week}",
                );
                $count++;
            }
        }

        $byManager = $scored
            ->filter(fn (array $row) => $row['recruiter']->reports_to_id !== null)
            ->groupBy(fn (array $row) => $row['recruiter']->reports_to_id);

        foreach ($byManager as $rows) {
            $manager = $rows->first()['recruiter']->reportsTo;
            $average = round((float) $rows->avg('score'), 1);

            if ($manager === null || $average >= $shortfallPercent) {
                continue;
            }

            $notifications->alert(
                $manager->user,
                'Performance',
                'Team below target',
                "Your direct reports averaged {$average}% month-to-date performance score across {$rows->count()} recruiter(s) (threshold {$shortfallPercent}%).",
                $average < $criticalPercent ? 'danger' : 'warning',
                null,
                "team-below-target-{$manager->id}-{$week}",
            );
            $count++;
        }

        return $count;
    }
}
