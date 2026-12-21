<?php

namespace App\Filament\Resources\SigningAuthorities\Pages;

use App\Filament\Resources\SigningAuthorities\SigningAuthorityResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageSigningAuthorities extends ManageRecords
{
    protected static string $resource = SigningAuthorityResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Add signing authority'),
        ];
    }
}
