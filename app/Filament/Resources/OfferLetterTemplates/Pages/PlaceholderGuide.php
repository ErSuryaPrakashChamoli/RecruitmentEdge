<?php

namespace App\Filament\Resources\OfferLetterTemplates\Pages;

use App\Filament\Resources\OfferLetterTemplates\OfferLetterTemplateResource;
use App\Services\OfferLetterPlaceholderGuide;
use Filament\Actions\Action;
use Filament\Resources\Pages\Page;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every placeholder a Word offer letter can use, sorted by what it becomes (words, a table or a picture) and, for words,
 * by what it is about, with the rules of each kind; to read here or download as a PDF or a Word file (owner, 2026-12-23).
 * Open to whoever may open the templates (OfferLetterTemplatePolicy::viewAny).
 */
class PlaceholderGuide extends Page
{
    protected static string $resource = OfferLetterTemplateResource::class;

    protected string $view = 'filament.resources.offer-letter-templates.placeholder-guide';

    protected static ?string $title = 'Placeholder guide';

    protected static ?string $breadcrumb = 'Placeholder guide';

    public function getSubheading(): string
    {
        return 'What you can type in a Word offer letter, sorted by what it becomes in the letter: words, a table or a picture.';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $guide = app(OfferLetterPlaceholderGuide::class);

        return ['kinds' => $guide->kinds(), 'rules' => $guide->rules()];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadPdf')
                ->label('Download PDF')
                ->icon('heroicon-o-arrow-down-tray')
                ->action(fn (): StreamedResponse => response()->streamDownload(function (): void {
                    echo app(OfferLetterPlaceholderGuide::class)->pdf();
                }, 'offer-letter-placeholders.pdf', ['Content-Type' => 'application/pdf'])),
            Action::make('downloadWord')
                ->label('Download Word')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn (): StreamedResponse => response()->streamDownload(function (): void {
                    echo app(OfferLetterPlaceholderGuide::class)->docx();
                }, 'offer-letter-placeholders.docx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'])),
        ];
    }
}
