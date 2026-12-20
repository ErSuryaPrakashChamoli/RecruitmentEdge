<?php

namespace App\Filament\Resources\RecruitmentRequisitions\Schemas;

use App\Enums\EmploymentType;
use App\Enums\Priority;
use App\Filament\Support\ActiveMasterDataOptions;
use App\Filament\Support\AmountInput;
use App\Filament\Support\ProfileOptionSelect;
use App\Models\Employee;
use App\Models\RecruitmentPipelineTemplate;
use App\Models\RecruitmentRequisition;
use App\Models\Shift;
use App\Services\Metrics\MetricPeriod;
use App\Services\Openings\RequisitionOpenings;
use App\Services\RequisitionService;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class RecruitmentRequisitionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Who takes up the openings')
                    ->description('One candidate per opening, whichever recruiter found them. An opening is free again when the candidate declines, is rejected, drops out or is put on hold.')
                    ->icon('heroicon-o-user-group')
                    ->collapsible()
                    ->hiddenOn('create')
                    ->schema([View::make('filament.components.requisition-openings')]),
                Section::make('Position')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema([
                        TextInput::make('code')
                            ->label('Requisition Code')
                            ->disabled()
                            ->dehydrated(false)
                            ->hidden(fn (string $operation): bool => $operation === 'create'),
                        Select::make('department_id')
                            ->relationship('department', 'name', ActiveMasterDataOptions::scope('department_id'))
                            ->required()
                            ->searchable()
                            ->preload(),
                        Select::make('designation_id')
                            ->relationship('designation', 'name', ActiveMasterDataOptions::scope('designation_id'))
                            ->required()
                            ->searchable()
                            ->preload(),
                        Select::make('location_id')
                            ->relationship('location', 'name', ActiveMasterDataOptions::scope('location_id'))
                            ->required()
                            ->searchable()
                            ->preload(),
                        TextInput::make('openings')
                            ->integer()
                            ->minValue(1)
                            ->default(1)
                            ->required()
                            ->helperText('No more candidates than this can be selected, offered or joined.')
                            ->rule(fn (?RecruitmentRequisition $record): Closure => self::coversTakenOpenings($record)),
                        Select::make('employment_type')
                            ->options(collect(EmploymentType::cases())->mapWithKeys(fn (EmploymentType $t) => [$t->value => $t->label()]))
                            ->required(),
                        Select::make('priority')
                            ->options(collect(Priority::cases())->mapWithKeys(fn (Priority $p) => [$p->value => $p->label()]))
                            ->default(Priority::Medium)
                            ->required(),
                    ]),
                Section::make('Requirements')
                    ->description('Who you are looking for. Candidates are matched and scored against these.')
                    ->icon('heroicon-o-clipboard-document-check')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema([
                        ProfileOptionSelect::qualification()
                            ->label('Minimum qualification')
                            ->required(),
                        Select::make('shift_id')
                            ->label('Shift')
                            // Sorted here: Filament leaves a list with labels of its own in the database's order.
                            ->relationship('workShift', 'name', fn (Builder $query, ?Model $record): Builder => ActiveMasterDataOptions::scope('shift_id')($query, $record)->orderBy('name'))
                            ->getOptionLabelFromRecordUsing(fn (Shift $record): string => $record->optionLabel())
                            ->searchable()
                            ->preload()
                            ->noOptionsMessage('No shifts yet. Add them under Organisation → Shifts.'),
                        TextInput::make('experience_min')
                            ->label('Min experience (years)')
                            ->numeric()
                            ->minValue(0)
                            ->required(),
                        TextInput::make('experience_max')
                            ->label('Max experience (years)')
                            ->numeric()
                            ->required()
                            ->gte('experience_min'),
                        AmountInput::make('salary_min')
                            ->label('Budget from (per year)')
                            ->placeholder('e.g. 2,00,000')
                            ->minValue(0)
                            ->required(),
                        AmountInput::make('salary_max')
                            ->label('Budget up to (per year)')
                            ->placeholder('e.g. 3,00,000')
                            ->required()
                            ->gte('salary_min'),
                        TagsInput::make('skills')
                            ->label('Key skills')
                            ->placeholder('Type a skill and press Enter or comma')
                            ->splitKeys([','])
                            ->required()
                            ->columnSpanFull(),
                    ]),
                Section::make('Ownership')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema([
                        Select::make('reporting_manager_id')
                            ->label('Reporting Manager')
                            ->relationship('reportingManager', 'first_name')
                            ->getOptionLabelFromRecordUsing(fn (Employee $record) => $record->fullName())
                            ->searchable()
                            ->preload(),
                        Select::make('hiring_manager_id')
                            ->label('Hiring Manager')
                            ->relationship('hiringManager', 'first_name')
                            ->getOptionLabelFromRecordUsing(fn (Employee $record) => $record->fullName())
                            ->required()
                            ->searchable()
                            ->preload(),
                        Select::make('assistant_manager_id')
                            ->label('Assistant Manager')
                            ->relationship('assistantManager', 'first_name')
                            ->getOptionLabelFromRecordUsing(fn (Employee $record) => $record->fullName())
                            ->searchable()
                            ->preload(),
                        Select::make('manager_id')
                            ->label('Manager')
                            ->relationship('manager', 'first_name')
                            ->getOptionLabelFromRecordUsing(fn (Employee $record) => $record->fullName())
                            ->searchable()
                            ->preload(),
                        Select::make('vp_hr_id')
                            ->label('VP HR')
                            ->relationship('vpHr', 'first_name')
                            ->getOptionLabelFromRecordUsing(fn (Employee $record) => $record->fullName())
                            ->searchable()
                            ->preload(),
                        Select::make('recruiters')
                            ->label('Assigned Recruiters')
                            ->relationship('recruiters', 'first_name')
                            ->getOptionLabelFromRecordUsing(fn (Employee $record) => $record->fullName())
                            ->multiple()
                            ->searchable()
                            ->preload(),
                    ]),
                Section::make('Timeline')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema([
                        DatePicker::make('target_joining_date')
                            ->required()
                            ->afterOrEqual('opening_date'),
                        DatePicker::make('opening_date')
                            ->default(fn (): string => MetricPeriod::now()->toDateString())
                            ->required(),
                        DatePicker::make('closing_date')
                            ->hint(fn (?RecruitmentRequisition $record): ?string => $record?->closingDateOverdueLabel())
                            ->hintIcon(fn (?RecruitmentRequisition $record): ?string => $record?->closingDateOverdueLabel() !== null ? 'heroicon-o-exclamation-triangle' : null)
                            ->hintColor('danger'),
                    ]),
                Section::make('Hiring Pipeline')
                    ->description('The stages this requisition\'s candidates move through. The template is copied onto the requisition, so later template changes never alter it.')
                    ->visibleOn('create')
                    ->schema([
                        Select::make('pipeline_template_id')
                            ->label('Pipeline template')
                            ->options(fn (): array => RecruitmentPipelineTemplate::activeOptions())
                            ->default(fn (): ?int => RecruitmentPipelineTemplate::query()->where('is_default', true)->value('id'))
                            ->placeholder('Default pipeline')
                            ->searchable(),
                    ]),
                Textarea::make('remarks')
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Says at the field what RequisitionService would refuse: fewer openings than candidates who already hold one.
     */
    private static function coversTakenOpenings(?RecruitmentRequisition $record): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($record): void {
            if ($record === null || (int) $value >= $record->openings) {
                return;
            }

            $summary = app(RequisitionOpenings::class)->summary($record);

            if ((int) $value < $summary->taken()) {
                $fail(RequisitionService::tooFewOpenings($summary));
            }
        };
    }
}
