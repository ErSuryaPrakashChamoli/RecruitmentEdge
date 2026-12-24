<?php

namespace App\Filament\Resources\ConsultantCategories\Pages;

use App\Filament\Resources\ConsultantCategories\ConsultantCategoryResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageConsultantCategories extends ManageRecords
{
    protected static string $resource = ConsultantCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Add consultant category'),
        ];
    }
}
