<?php

namespace App\Filament\Resources\InformationSheets\Pages;

use App\Filament\Resources\InformationSheets\Actions\InformationSheetActions;
use App\Filament\Resources\InformationSheets\Concerns\SharesInformationForm;
use App\Filament\Resources\InformationSheets\InformationSheetResource;
use Filament\Resources\Pages\ListRecords;

class ListInformationSheets extends ListRecords
{
    use SharesInformationForm;

    protected static string $resource = InformationSheetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            InformationSheetActions::send(),
            InformationSheetActions::myLink(),
        ];
    }

    public function getSubheading(): ?string
    {
        return auth()->user()?->employee_id === null
            ? 'Your login is not linked to an employee, so it has no form link. Recruiters see theirs here.'
            : null;
    }
}
