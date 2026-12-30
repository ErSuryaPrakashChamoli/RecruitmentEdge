<?php

namespace App\Filament\Resources\Offers\Pages;

use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\Offers\Tables\OffersTable;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewOffer extends ViewRecord
{
    protected static string $resource = OfferResource::class;

    protected function getHeaderActions(): array
    {
        return [
            OffersTable::sendOfferLinkAction(),
            OffersTable::copyOfferLinkAction(),
            OffersTable::downloadSignedLetterAction(),
            OffersTable::makeSignedLetterAction(),
            EditAction::make(),
        ];
    }
}
