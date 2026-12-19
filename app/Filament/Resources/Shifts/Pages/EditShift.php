<?php

namespace App\Filament\Resources\Shifts\Pages;

use App\Filament\Actions\MasterDataLifecycleActions;
use App\Filament\Resources\Shifts\ShiftResource;
use Filament\Resources\Pages\EditRecord;

class EditShift extends EditRecord
{
    protected static string $resource = ShiftResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...MasterDataLifecycleActions::all(),
        ];
    }
}
