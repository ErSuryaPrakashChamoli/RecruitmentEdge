<?php

namespace App\Filament\Resources\Interviews\Pages;

use App\Filament\Actions\OpenFileAction;
use App\Filament\Resources\Interviews\InterviewResource;
use App\Filament\Resources\Interviews\Schemas\InterviewerBriefing;
use App\Filament\Resources\Interviews\Tables\InterviewsTable;
use App\Http\Controllers\InterviewResumeController;
use App\Models\Interview;
use App\Services\MaskedResumes;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;
use Illuminate\Support\Js;

class ViewInterview extends ViewRecord
{
    protected static string $resource = InterviewResource::class;

    /**
     * The interviewer's copy of the resume is made now if it is not there yet (an interview booked before copies were made
     * ahead), so that "Resume" opens it at once a few seconds later (MaskedResumes).
     */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        $candidate = $this->interview()->candidateApplication?->candidate;

        if ($candidate !== null && InterviewerBriefing::masksResume($this->interview())) {
            app(MaskedResumes::class)->prepare($candidate);
        }
    }

    /**
     * Whom and for what, in the heading: an interviewer who has no access to candidates sees it only here.
     */
    public function getHeading(): string
    {
        return "Interview with {$this->interview()->candidateApplication->candidate->full_name}";
    }

    public function getSubheading(): string
    {
        $interview = $this->interview();

        return collect([
            InterviewsTable::roundLabel($interview->round_number).' round',
            $interview->round_name,
            $interview->candidateApplication->requisition?->designation?->name,
        ])->filter()->implode(' · ');
    }

    /**
     * The interview, then what its interviewer reads before giving feedback (InterviewerBriefing), then this round's feedback.
     */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getFormContentComponent(),
            InterviewerBriefing::candidateProgress($this->interview()),
            InterviewerBriefing::informationForm($this->interview()),
            InterviewerBriefing::otherRoundsFeedback($this->interview()),
            $this->getRelationManagersContentComponent(),
        ]);
    }

    private function interview(): Interview
    {
        /** @var Interview */
        return $this->getRecord();
    }

    protected function getHeaderActions(): array
    {
        return [
            InterviewsTable::addFeedbackAction()->color('primary'),
            $this->resumeAction(),
            EditAction::make(),
        ];
    }

    /**
     * The candidate's resume, in a new window. The link is made on the click, as it lasts only a few minutes: the copy with
     * the phone numbers and email blacked out for the interviewer (InterviewerBriefing::masksResume()), else the original.
     */
    private function resumeAction(): Action
    {
        return Action::make('openResume')
            ->label('Resume')
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->visible(fn (): bool => InterviewerBriefing::resumePath($this->interview()) !== null)
            ->action(function (): void {
                $interview = $this->interview();
                $url = InterviewerBriefing::masksResume($interview)
                    ? InterviewResumeController::url($interview)
                    : OpenFileAction::url((string) InterviewerBriefing::resumePath($interview));

                $this->js('window.open('.Js::from($url).", '_blank', 'noopener')");
            });
    }
}
