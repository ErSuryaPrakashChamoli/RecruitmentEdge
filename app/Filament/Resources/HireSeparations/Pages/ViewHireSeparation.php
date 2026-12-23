<?php

namespace App\Filament\Resources\HireSeparations\Pages;

use App\Filament\Resources\HireSeparations\Actions\WithdrawSeparationAction;
use App\Filament\Resources\HireSeparations\HireSeparationResource;
use Filament\Resources\Pages\ViewRecord;

class ViewHireSeparation extends ViewRecord
{
    protected static string $resource = HireSeparationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            WithdrawSeparationAction::make(),
        ];
    }
}
