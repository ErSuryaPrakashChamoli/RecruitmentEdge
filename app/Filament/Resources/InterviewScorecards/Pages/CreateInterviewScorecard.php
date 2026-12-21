<?php

namespace App\Filament\Resources\InterviewScorecards\Pages;

use App\Filament\Concerns\GuardsDomainExceptions;
use App\Filament\Resources\InterviewScorecards\InterviewScorecardResource;
use App\Services\InterviewRatings\InterviewScorecardService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateInterviewScorecard extends CreateRecord
{
    use GuardsDomainExceptions;

    protected static string $resource = InterviewScorecardResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        return self::guarded('Round type could not be created', fn () => app(InterviewScorecardService::class)->create(auth()->user(), $data));
    }
}
