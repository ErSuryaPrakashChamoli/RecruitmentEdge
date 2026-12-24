<?php

namespace App\Filament\Resources\JoiningAssetRequests\Pages;

use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\JoiningAssetRequests\Actions\JoinerAssetActions;
use App\Filament\Resources\JoiningAssetRequests\JoiningAssetRequestResource;
use App\Models\JoiningAssetRequest;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/**
 * One new joiner's assets: for the asset team the answer, for the recruiter the way back to the joining.
 */
class ViewJoiningAssetRequest extends ViewRecord
{
    protected static string $resource = JoiningAssetRequestResource::class;

    public function getTitle(): string
    {
        return (string) static::getResource()::getRecordTitle($this->getRecord());
    }

    protected function getHeaderActions(): array
    {
        return [
            JoinerAssetActions::markReadyAction(),
            JoinerAssetActions::markNotReadyAction(),
            JoinerAssetActions::updateHandoverAction(),
            Action::make('openJoining')
                ->label('Open joining')
                ->icon(Heroicon::OutlinedUserPlus)
                ->color('gray')
                ->visible(fn (): bool => $this->request()->joining !== null && (bool) auth()->user()?->can('view', $this->request()->joining))
                ->url(fn (): string => CandidateJoiningResource::getUrl('view', ['record' => $this->request()->candidate_joining_id])),
        ];
    }

    private function request(): JoiningAssetRequest
    {
        /** @var JoiningAssetRequest $request */
        $request = $this->getRecord();

        return $request;
    }
}
