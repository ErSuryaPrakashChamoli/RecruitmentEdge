<?php

namespace App\Filament\Resources\Candidates\RelationManagers;

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\Priority;
use App\Filament\Resources\CandidateApplications\Pages\CreateCandidateApplication;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Models\Employee;
use App\Services\RecruitmentActivityService;
use App\Services\SequenceCodeGenerator;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;

class ApplicationsRelationManager extends RelationManager
{
    protected static string $relationship = 'applications';

    #[On('refresh-page')]
    public function refreshApplications(): void {}

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('requisition_id')
                    ->relationship(
                        'requisition',
                        'code',
                        modifyQueryUsing: fn (Builder $query, string $operation): Builder => $operation === 'create'
                            ? RecruitmentRequisitionResource::applicationTargetQuery($query)
                            : $query,
                    )
                    ->helperText(fn (string $operation): ?string => $operation === 'create' ? RecruitmentRequisitionResource::applicationTargetHelperText() : 'Use "Move to requisition" on the application to change it.')
                    ->required()
                    ->disabled(fn (string $operation): bool => $operation !== 'create')
                    ->searchable()
                    ->preload(),
                // Phase 8.10 (P810-SEC-004): yourself or your team; the create action re-checks.
                Select::make('recruiter_id')
                    ->relationship('recruiter', 'first_name', modifyQueryUsing: fn (Builder $query): Builder => $query->whereIn('employees.id', app(RecruitmentActivityService::class)->recruitersFor(Filament::auth()->user())->select('id')))
                    ->getOptionLabelFromRecordUsing(fn (Employee $record) => $record->fullName())
                    ->required()
                    ->disabled(fn (string $operation): bool => $operation !== 'create')
                    ->searchable()
                    ->preload(),
                Select::make('priority')
                    ->options(collect(Priority::cases())->mapWithKeys(fn (Priority $p) => [$p->value => $p->label()]))
                    ->default(Priority::Medium)
                    ->required(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('application_code')
            ->columns([
                TextColumn::make('application_code')
                    ->label('Application'),
                TextColumn::make('requisition.code')
                    ->label('Requisition'),
                TextColumn::make('current_stage')
                    ->badge()
                    ->formatStateUsing(fn (CandidateStage $state) => $state->label()),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (ApplicationStatus $state) => $state->label()),
                TextColumn::make('recruiter.first_name')
                    ->label('Recruiter')
                    ->formatStateUsing(fn ($record) => $record->recruiter->fullName()),
            ])
            ->headerActions([
                CreateAction::make()
                    ->mutateFormDataUsing(function (array $data): array {
                        CreateCandidateApplication::ensureRequisitionAcceptsApplications($data['requisition_id'] ?? null);
                        CreateCandidateApplication::ensureCandidateAndRecruiterInScope($this->getOwnerRecord()->getKey(), $data['recruiter_id'] ?? null);

                        $data['application_code'] = app(SequenceCodeGenerator::class)->next('APP');
                        $data['current_stage'] = CandidateStage::Sourced;
                        $data['status'] = ApplicationStatus::Active;
                        $data['application_date'] = now();

                        return $data;
                    })
                    // The candidate page shows the new application's card straight away.
                    ->after(fn (self $livewire) => $livewire->dispatch('refresh-page')),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([]);
    }
}
