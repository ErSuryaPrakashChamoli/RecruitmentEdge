<?php

namespace App\Filament\Resources\Interviews\Schemas;

use App\Enums\StageHistoryEvent;
use App\Filament\Resources\CandidateApplications\Tables\CandidateApplicationsTable;
use App\Filament\Resources\Interviews\Tables\InterviewsTable;
use App\Http\Controllers\InterviewResumeController;
use App\Models\CandidateApplication;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateJoining;
use App\Models\CandidateStageHistory;
use App\Models\Interview;
use App\Models\Offer;
use App\Services\MaskedResumes;
use App\Services\Metrics\MetricPeriod;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the interviewer reads on the interview's page (owner, 2026-12-22): the information form the candidate filled in,
 * with the phone numbers (theirs and their references'), email and Aadhaar number masked, and the feedback of every other
 * round of the application, earlier and later, with the pay proposed there (InterviewPolicy::viewProposedPay()), so an
 * interviewer also learns what became of the candidate after their own round, and where the candidate is now: the stages,
 * the recruiter's steps, the offer and the joining, never the salary offered. The resume opens as a copy with its phone
 * numbers and email blacked out (InterviewResumeController). Whoever else opens the page reads the same; the form and the
 * resume unmasked only when they may read them on the candidate's page as well and are not the interviewer.
 */
class InterviewerBriefing
{
    public static function candidateProgress(Interview $interview): Section
    {
        $application = $interview->candidateApplication;

        return Section::make('Where the candidate is now')
            ->key('candidateProgress')
            ->description('Every step taken with this candidate, the offer and the joining. The salary offered is not shown.')
            ->schema($application === null ? [] : [View::make('filament.components.interview-candidate-progress')->viewData(self::progress($application))])
            ->collapsible()
            ->visible($application !== null);
    }

    /**
     * What the progress section shows. The offer goes to the view for its status and dates; the view shows no amount of it.
     *
     * @return array{application: CandidateApplication, steps: list<array{label: string, state: string}>, history: Collection<int, CandidateStageHistory>, offer: ?Offer, joining: ?CandidateJoining, timezone: string}
     */
    public static function progress(CandidateApplication $application): array
    {
        return [
            'application' => $application,
            'steps' => CandidateApplicationsTable::stageJourney($application),
            'history' => $application->stageHistory()
                ->where(fn (Builder $steps): Builder => $steps->pipelineStageEntries()->orWhere(fn (Builder $other): Builder => $other
                    ->whereNotIn('event', [StageHistoryEvent::StageEntered->value, StageHistoryEvent::PipelineRemapped->value])))
                ->with(['changedBy', 'newPipelineStage'])
                ->get(),
            'offer' => $application->offers()->latest('id')->first(),
            'joining' => $application->joining()->first(),
            'timezone' => MetricPeriod::timezone(),
        ];
    }

    public static function informationForm(Interview $interview): Section
    {
        $sheet = self::informationSheet($interview);
        $masked = $sheet !== null && self::masksContactDetails($interview, $sheet);

        return Section::make('Information form')
            ->key('informationForm')
            ->description($sheet === null ? null : 'Filled in by the candidate on '.$sheet->submitted_at->setTimezone(MetricPeriod::timezone())->format('j M Y, g:i a').'.'
                .($masked ? ' Phone numbers (the candidate\'s and the references\'), email and Aadhaar number are masked.' : ''))
            ->schema($sheet === null ? [] : [View::make('filament.components.information-sheet')->viewData([
                'sheet' => $sheet,
                'masked' => $masked,
                'resumeUrl' => $masked && self::resumePath($interview) !== null ? InterviewResumeController::url($interview) : null,
            ])])
            ->collapsible()
            ->visible($sheet !== null);
    }

    public static function otherRoundsFeedback(Interview $interview): Section
    {
        $others = self::otherRounds($interview);

        return Section::make('Feedback from the other rounds')
            ->key('otherRoundsFeedback')
            ->description('What the interviewers of this candidate\'s other rounds, before and after this one, wrote and proposed.')
            ->schema($others->isEmpty() ? [] : [View::make('filament.components.interview-other-rounds')->viewData(['interviews' => $others])])
            ->collapsible()
            ->visible($others->isNotEmpty());
    }

    /**
     * The candidate's latest information form that came in, as on their own page.
     */
    public static function informationSheet(Interview $interview): ?CandidateInformationSheet
    {
        return $interview->candidateApplication?->candidate?->informationSheets()->first();
    }

    /**
     * The candidate's resume, or the one that came with their information form.
     */
    public static function resumePath(Interview $interview): ?string
    {
        $candidate = $interview->candidateApplication?->candidate;

        return $candidate === null ? null : MaskedResumes::sourcePath($candidate);
    }

    /**
     * The interviewer never opens the original resume, nor does anybody who could not open it on the candidate's page:
     * they read the copy with the phone numbers and email blacked out.
     */
    public static function masksResume(Interview $interview): bool
    {
        $user = auth()->user();
        $candidate = $interview->candidateApplication?->candidate;

        return $user === null || $candidate === null || $interview->isInterviewer($user) || ! $user->can('view', $candidate);
    }

    /**
     * The interviewer never reads the phone numbers, email or Aadhaar number on the form, and nor does anybody who could not
     * read the form on the candidate's page.
     */
    public static function masksContactDetails(Interview $interview, CandidateInformationSheet $sheet): bool
    {
        $user = auth()->user();

        return $user === null || $interview->isInterviewer($user) || ! $user->can('view', $sheet);
    }

    /**
     * The other interviews of the same application that have feedback, held before or after this one, the earliest first.
     *
     * @return Collection<int, Interview>
     */
    public static function otherRounds(Interview $interview): Collection
    {
        return $interview->candidateApplication->interviews()
            ->whereKeyNot($interview->getKey())
            ->whereHas('feedback')
            ->with(['feedback.interviewer', 'scorecard'])
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * "First round (HR Round)"
     */
    public static function roundHeading(Interview $interview): string
    {
        return InterviewsTable::roundLabel((int) $interview->round_number).' round ('.($interview->round_name ?: $interview->ratingScorecard()->name).')';
    }
}
