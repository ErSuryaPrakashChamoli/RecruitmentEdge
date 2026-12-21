<?php

namespace App\Filament\Resources\SalaryStructures\Pages;

use App\Filament\Concerns\GuardsDomainExceptionsOnSave;
use App\Filament\Resources\SalaryStructures\SalaryStructureResource;
use Filament\Resources\Pages\CreateRecord;

class CreateSalaryStructure extends CreateRecord
{
    use GuardsDomainExceptionsOnSave;

    protected static string $resource = SalaryStructureResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return [...$data, 'statutory' => $data['statutory'] ?? [], 'created_by' => auth()->user()?->employee_id];
    }
}
