<?php

namespace App\Filament\Resources\InterviewScorecards\Pages;

use App\Filament\Actions\MasterDataLifecycleActions;
use App\Filament\Concerns\GuardsDomainExceptions;
use App\Filament\Resources\InterviewScorecards\InterviewScorecardResource;
use App\Models\InterviewScorecard;
use App\Services\InterviewRatings\InterviewScorecardService;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditInterviewScorecard extends EditRecord
{
    use GuardsDomainExceptions;

    protected static string $resource = InterviewScorecardResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...MasterDataLifecycleActions::all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var InterviewScorecard $record */
        return self::guarded('Round type could not be saved', fn () => app(InterviewScorecardService::class)->update(auth()->user(), $record, $data));
    }
}
