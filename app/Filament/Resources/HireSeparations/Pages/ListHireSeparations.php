<?php

namespace App\Filament\Resources\HireSeparations\Pages;

use App\Filament\Resources\HireSeparations\HireSeparationResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListHireSeparations extends ListRecords
{
    protected static string $resource = HireSeparationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Raise separation'),
        ];
    }
}
