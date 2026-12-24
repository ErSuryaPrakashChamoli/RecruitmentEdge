<?php

namespace App\Filament\Resources\OfferLetterTemplates\Pages;

use App\Filament\Concerns\GuardsDomainExceptionsOnSave;
use App\Filament\Concerns\KeepsUploadsOfAStoppedSave;
use App\Filament\Resources\OfferLetterTemplates\Actions\OfferLetterTemplateActions;
use App\Filament\Resources\OfferLetterTemplates\OfferLetterTemplateResource;
use Filament\Resources\Pages\CreateRecord;

class CreateOfferLetterTemplate extends CreateRecord
{
    use GuardsDomainExceptionsOnSave;
    use KeepsUploadsOfAStoppedSave;

    protected static string $resource = OfferLetterTemplateResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->rememberStoredUploads($data, 'file_path', 'logo_path');

        if (filled($data['file_path'] ?? null)) {
            OfferLetterTemplateActions::guardPlaceholders($data['file_path']);
        }

        $data['created_by'] = auth()->user()?->employee_id;

        return $data;
    }
}
