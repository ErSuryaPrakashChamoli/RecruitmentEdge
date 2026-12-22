<?php

namespace App\Filament\Resources\Interviews\Pages;

use App\Filament\Resources\Interviews\InterviewResource;
use App\Filament\Resources\Interviews\Tables\InterviewsTable;
use App\Models\Interview;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewInterview extends ViewRecord
{
    protected static string $resource = InterviewResource::class;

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

    private function interview(): Interview
    {
        /** @var Interview */
        return $this->getRecord();
    }

    protected function getHeaderActions(): array
    {
        return [
            InterviewsTable::addFeedbackAction()->color('primary'),
            EditAction::make(),
        ];
    }
}
