<?php

namespace App\Filament\Resources\RecruitmentRequisitions\Pages;

use App\Filament\Concerns\GuardsDomainExceptions;
use App\Filament\Pages\AiCopilot;
use App\Filament\Resources\RecruitmentRequisitions\Actions\RequisitionLifecycleActions;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Models\RecruitmentRequisition;
use App\Services\RequisitionService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

class EditRecruitmentRequisition extends EditRecord
{
    use GuardsDomainExceptions;

    protected static string $resource = RecruitmentRequisitionResource::class;

    /**
     * Kept between the two hooks of one save, never sent to the browser.
     *
     * @var array<int, int>
     */
    protected array $previousRecruiterIds = [];

    public function getSubheading(): ?string
    {
        /** @var RecruitmentRequisition $requisition */
        $requisition = $this->getRecord();

        return "Status: {$requisition->status->label()} · Positions filled: {$requisition->filledOpeningsCount()} of {$requisition->openings} requested";
    }

    /**
     * Through RequisitionService: the openings never go below the places already taken.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return self::guarded('Requisition not saved', fn (): Model => app(RequisitionService::class)->update($record, Filament::auth()->user(), $data));
    }

    /**
     * The form saves the recruiters itself, between these two hooks.
     */
    protected function beforeSave(): void
    {
        /** @var RecruitmentRequisition $requisition */
        $requisition = $this->getRecord();
        $this->previousRecruiterIds = $requisition->recruiters()->pluck('employees.id')->all();
    }

    protected function afterSave(): void
    {
        /** @var RecruitmentRequisition $requisition */
        $requisition = $this->getRecord();
        app(RequisitionService::class)->recruitersChanged($requisition, $this->previousRecruiterIds, Filament::auth()->user());
    }

    protected function getHeaderActions(): array
    {
        return [
            ...RequisitionLifecycleActions::make(),
            Action::make('askAi')
                ->label('Ask AI about this requisition')
                ->icon(Heroicon::OutlinedSparkles)
                ->color('gray')
                ->visible(fn (): bool => AiCopilot::canAccess())
                ->url(fn () => AiCopilot::linkForContext('requisition', $this->record->id)),
            DeleteAction::make(),
            ForceDeleteAction::make(),
            // SaaS-3: restoring an active requisition takes room under the plan's limit.
            RestoreAction::make()
                ->using(fn (RecruitmentRequisition $record): bool => (bool) self::guarded('Requisition not restored', fn () => app(RequisitionService::class)->restore($record, Filament::auth()->user()))),
        ];
    }
}
