<?php

namespace App\Filament\Resources\InformationSheets\Pages;

use App\Filament\Resources\InformationSheets\Actions\InformationSheetActions;
use App\Filament\Resources\InformationSheets\Concerns\SharesInformationForm;
use App\Filament\Resources\InformationSheets\InformationSheetResource;
use Filament\Resources\Pages\ViewRecord;

class ViewInformationSheet extends ViewRecord
{
    use SharesInformationForm;

    protected static string $resource = InformationSheetResource::class;

    protected function getHeaderActions(): array
    {
        return InformationSheetActions::forRecord();
    }

    public function getTitle(): string
    {
        return $this->getRecord()->full_name;
    }
}
