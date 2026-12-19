<?php

namespace App\Filament\Resources\Shifts\Pages;

use App\Filament\Actions\MasterDataLifecycleActions;
use App\Filament\Resources\Shifts\ShiftResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewShift extends ViewRecord
{
    protected static string $resource = ShiftResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            ...MasterDataLifecycleActions::all(),
        ];
    }
}
