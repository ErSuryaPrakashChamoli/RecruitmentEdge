<?php

namespace App\Filament\Resources\InterviewScorecards\Pages;

use App\Filament\Actions\MasterDataLifecycleActions;
use App\Filament\Resources\InterviewScorecards\InterviewScorecardResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewInterviewScorecard extends ViewRecord
{
    protected static string $resource = InterviewScorecardResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            ...MasterDataLifecycleActions::all(),
        ];
    }
}
