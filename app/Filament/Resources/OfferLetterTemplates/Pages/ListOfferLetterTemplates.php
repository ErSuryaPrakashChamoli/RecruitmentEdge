<?php

namespace App\Filament\Resources\OfferLetterTemplates\Pages;

use App\Enums\OfferLetterTemplateFormat;
use App\Filament\Resources\OfferLetterTemplates\Actions\OfferLetterTemplateActions;
use App\Filament\Resources\OfferLetterTemplates\OfferLetterTemplateResource;
use App\Models\OfferLetterTemplate;
use App\Services\WordToPdfConverter;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListOfferLetterTemplates extends ListRecords
{
    protected static string $resource = OfferLetterTemplateResource::class;

    /**
     * Said here because nothing else shows it: the letters still go out, only plainer.
     */
    public function getSubheading(): ?string
    {
        if (app(WordToPdfConverter::class)->keepsWordLayout() || OfferLetterTemplate::query()->where('is_active', true)->where('format', OfferLetterTemplateFormat::Word)->doesntExist()) {
            return null;
        }

        return 'LibreOffice Writer is not installed on this server, so letters made from a Word file go out as a simpler PDF. Ask whoever runs the server to install it.';
    }

    protected function getHeaderActions(): array
    {
        return [
            OfferLetterTemplateActions::placeholderGuide(),
            CreateAction::make(),
        ];
    }
}
