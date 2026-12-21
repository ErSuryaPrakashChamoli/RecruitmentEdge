<?php

namespace App\Filament\Resources\SalaryStructures\Pages;

use App\Filament\Concerns\GuardsDomainExceptionsOnSave;
use App\Filament\Resources\SalaryStructures\SalaryStructureResource;
use App\Models\SalaryStructure;
use App\Services\Salary\SalaryStructureDefinition;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditSalaryStructure extends EditRecord
{
    use GuardsDomainExceptionsOnSave;

    protected static string $resource = SalaryStructureResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, 'components' => SalaryStructureDefinition::forForm($data['components'] ?? [])];
    }

    /**
     * A component added on this page got its own key with the save: without it a second save would take it for a new one.
     */
    protected function afterSave(): void
    {
        $this->fillForm();
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->hidden(fn (SalaryStructure $record): bool => $record->isReferenced()),
        ];
    }
}
