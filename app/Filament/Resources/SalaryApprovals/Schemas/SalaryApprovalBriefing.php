<?php

namespace App\Filament\Resources\SalaryApprovals\Schemas;

use App\Filament\Actions\OpenFileAction;
use App\Filament\Resources\Candidates\Schemas\CandidateForm;
use App\Filament\Resources\Candidates\Schemas\CandidateInfolist;
use App\Filament\Resources\Offers\Schemas\OfferCompensationFields;
use App\Http\Controllers\InterviewResumeController;
use App\Models\Candidate;
use App\Models\CandidateInformationSheet;
use App\Models\Interview;
use App\Models\SalaryApproval;
use App\Services\ExperienceDuration;
use App\Services\MaskedResumes;
use App\Services\Metrics\MetricPeriod;
use App\Services\SalaryApprovals\SalaryProofs;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the approvers of a salary read beside it, on the request itself (owner, 2026-12-25): what the candidate brings, earns
 * and expects, the papers that show what they earn now (SalaryProofs), every interviewer's feedback with the pay proposed
 * there, and the information form the candidate filled in. As for an interviewer (InterviewerBriefing), the form's phone
 * numbers, email and Aadhaar number are masked and the resume opens as a copy with its phone numbers and email blacked out,
 * unless the approver may read the form or the candidate on the candidate's own page.
 */
final class SalaryApprovalBriefing
{
    public static function candidate(): Section
    {
        $candidate = self::candidateOf(...);

        return Section::make('About the candidate')
            ->key('aboutTheCandidate')
            ->columns(['default' => 2, 'lg' => 4])
            ->collapsible()
            ->schema([
                TextEntry::make('candidate_experience')->label('Experience')
                    ->state(fn (SalaryApproval $record): string => SalaryProofs::areNeededFor($candidate($record))
                        ? 'Has worked before'.(($total = ExperienceDuration::label($candidate($record)->total_experience)) !== null && $total !== 'Fresher' ? ", {$total} in all" : '')
                        : 'Fresher'),
                TextEntry::make('candidate_relevant_experience')->label('Relevant experience')
                    ->state(fn (SalaryApproval $record): ?string => ExperienceDuration::label($candidate($record)->relevant_experience))
                    ->placeholder('—'),
                TextEntry::make('candidate_current_company')->label('Current company')
                    ->state(fn (SalaryApproval $record): ?string => $candidate($record)->current_company)
                    ->placeholder('—'),
                TextEntry::make('candidate_current_designation')->label('Current designation')
                    ->state(fn (SalaryApproval $record): ?string => $candidate($record)->current_designation)
                    ->placeholder('—'),
                TextEntry::make('candidate_current_salary')->label('Current salary')
                    ->state(fn (SalaryApproval $record): ?string => $candidate($record)->current_salary === null ? null : CandidateInfolist::salary($candidate($record)->current_salary, $candidate($record)->current_salary_basis))
                    ->placeholder('—'),
                TextEntry::make('candidate_expected_salary')->label('Expected salary')
                    ->state(fn (SalaryApproval $record): ?string => $candidate($record)->expected_salary === null ? null : CandidateInfolist::salary($candidate($record)->expected_salary, $candidate($record)->expected_salary_basis))
                    ->placeholder('—'),
                TextEntry::make('candidate_notice_period')->label('Notice period')
                    ->state(fn (SalaryApproval $record): ?string => ($days = $candidate($record)->notice_period_days) === null ? null : (CandidateForm::NOTICE_PERIODS[(int) $days] ?? "{$days} days"))
                    ->placeholder('—'),
                TextEntry::make('candidate_qualification')->label('Qualification')
                    ->state(fn (SalaryApproval $record): ?string => $candidate($record)->qualification)
                    ->placeholder('—'),
                TextEntry::make('candidate_current_city')->label('Current city')
                    ->state(fn (SalaryApproval $record): ?string => $candidate($record)->current_city)
                    ->placeholder('—'),
                TextEntry::make('proposed_net_pay')->label('Net pay proposed by the interviewers')
                    ->state(fn (SalaryApproval $record): array => OfferCompensationFields::proposedPay($record->offer->candidateApplication))
                    ->listWithLineBreaks()
                    ->helperText('A suggestion for reference only.')
                    ->columnSpan(['default' => 2, 'lg' => 3])
                    ->visible(fn (SalaryApproval $record): bool => OfferCompensationFields::proposedPay($record->offer->candidateApplication) !== []),
            ]);
    }

    /**
     * The proofs of what the candidate earns now, or a word on why there are none.
     */
    public static function proofs(): Section
    {
        return Section::make('Supporting documents for the salary')
            ->key('salaryProofs')
            ->description(fn (SalaryApproval $record): string => match (true) {
                SalaryProofs::of(self::candidateOf($record))->isNotEmpty() => 'What the candidate earns now, as these papers show. Each opens in a new tab.',
                SalaryProofs::areNeededFor(self::candidateOf($record)) => 'None came with this salary, though the candidate has worked before. Send it back to ask for a salary slip, a bank statement or the offer letter of the last employer.',
                default => 'None: the candidate is a fresher.',
            })
            ->schema(fn (SalaryApproval $record): array => ($documents = SalaryProofs::of(self::candidateOf($record)))->isEmpty() ? [] : [
                View::make('filament.components.salary-proofs')->viewData(['documents' => $documents, 'timezone' => MetricPeriod::timezone()]),
            ]);
    }

    public static function feedback(): Section
    {
        return Section::make('Interview feedback')
            ->key('interviewFeedback')
            ->description('What every interviewer of this candidate wrote, rated and proposed, the earliest round first.')
            ->collapsible()
            ->visible(fn (SalaryApproval $record): bool => self::interviews($record)->isNotEmpty())
            ->schema(fn (SalaryApproval $record): array => self::interviews($record)->isEmpty() ? [] : [
                View::make('filament.components.interview-other-rounds')->viewData(['interviews' => self::interviews($record)]),
            ]);
    }

    public static function informationForm(): Section
    {
        return Section::make('Information form')
            ->key('informationForm')
            ->description(fn (SalaryApproval $record): ?string => ($sheet = self::informationSheet($record)) === null ? null
                : 'Filled in by the candidate on '.$sheet->submitted_at->setTimezone(MetricPeriod::timezone())->format('j M Y, g:i a').'.'
                    .(self::masksContactDetails($sheet) ? ' Phone numbers (the candidate\'s and the references\'), email and Aadhaar number are masked.' : ''))
            ->collapsible()
            ->visible(fn (SalaryApproval $record): bool => self::informationSheet($record) !== null)
            ->schema(fn (SalaryApproval $record): array => ($sheet = self::informationSheet($record)) === null ? [] : [
                View::make('filament.components.information-sheet')->viewData([
                    'sheet' => $sheet,
                    'masked' => self::masksContactDetails($sheet),
                    'resumeUrl' => self::masksContactDetails($sheet) && self::masksResume($record) ? self::resumeUrl($record) : null,
                ]),
            ]);
    }

    public static function candidateOf(SalaryApproval $approval): Candidate
    {
        return $approval->offer->candidateApplication->candidate;
    }

    /**
     * Where the candidate's resume opens for this reader, made on the click (the link lasts a few minutes): the copy with the
     * phone numbers and email blacked out, unless they may open the candidate. None without a resume.
     */
    public static function resumeUrl(SalaryApproval $approval): ?string
    {
        $path = MaskedResumes::sourcePath(self::candidateOf($approval));

        return match (true) {
            $path === null => null,
            self::masksResume($approval) => InterviewResumeController::url($approval),
            default => OpenFileAction::url($path),
        };
    }

    public static function masksResume(SalaryApproval $approval): bool
    {
        return ! (bool) auth()->user()?->can('view', self::candidateOf($approval));
    }

    /**
     * The interviews of the application whose offer this is that have feedback, the earliest first.
     *
     * @return Collection<int, Interview>
     */
    public static function interviews(SalaryApproval $approval): Collection
    {
        return $approval->offer->candidateApplication->interviews()
            ->whereHas('feedback')
            ->with(['feedback.interviewer', 'scorecard'])
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->get();
    }

    private static function informationSheet(SalaryApproval $approval): ?CandidateInformationSheet
    {
        return self::candidateOf($approval)->informationSheets()->first();
    }

    private static function masksContactDetails(CandidateInformationSheet $sheet): bool
    {
        return ! (bool) auth()->user()?->can('view', $sheet);
    }
}
