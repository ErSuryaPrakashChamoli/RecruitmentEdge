<?php

namespace App\Filament\Resources\CandidateJoinings\Schemas;

use App\Enums\EmployeeStatus;
use App\Filament\Resources\Offers\Schemas\HumiqPlacementFields;
use App\Filament\Support\NameInput;
use App\Models\CandidateJoining;
use App\Models\Employee;
use App\Models\Shift;
use App\Services\OnboardingSections;
use Closure;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

/**
 * Everything HR needs to onboard one person: the employment details the recruiter settles, and the candidate's own
 * (OnboardingSections), whoever fills them. Nothing is compulsory here, so a half-filled record can be saved; what a
 * hand-over still waits for is listed on top.
 */
class OnboardingDetailsForm
{
    /**
     * @param  Closure(CandidateJoining): list<string>  $missing
     */
    public static function configure(Schema $schema, Closure $missing): Schema
    {
        return $schema->columns(1)->components([
            CandidateJoiningForm::journey(),
            Section::make('Needed before the hand-over')
                ->schema([
                    TextEntry::make('missing')->hiddenLabel()->listWithLineBreaks()->bulleted()
                        ->state(fn (CandidateJoining $record): array => $missing($record))
                        ->placeholder('Nothing is missing: this person can be handed over.'),
                ]),
            Section::make('Employment details')
                ->description('What the offer and the requisition already say, and what HR needs on top.')
                ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                ->schema([
                    TextEntry::make('designation')->state(fn (CandidateJoining $record): ?string => $record->offer?->designation?->name ?? $record->candidateApplication?->requisition?->designation?->name)->placeholder('—'),
                    TextEntry::make('department')->state(fn (CandidateJoining $record): ?string => ($record->offer?->offeredDepartment() ?? $record->candidateApplication?->requisition?->department)?->name)->placeholder('—'),
                    TextEntry::make('location')->state(fn (CandidateJoining $record): ?string => $record->offer?->location?->name ?? $record->candidateApplication?->requisition?->location?->name)->placeholder('—'),
                    TextEntry::make('employment_type')->state(fn (CandidateJoining $record): ?string => ($record->offer?->offeredEmploymentType() ?? $record->candidateApplication?->requisition?->employment_type)?->label())->placeholder('—'),
                    TextEntry::make('joining_date')->state(fn (CandidateJoining $record): ?string => $record->expected_doj?->format('d M Y'))->placeholder('—'),
                    Select::make('reporting_manager_id')->label('Reporting manager')
                        ->options(fn (): array => Employee::query()->where('status', EmployeeStatus::Active->value)->orderBy('first_name')->get()
                            ->mapWithKeys(fn (Employee $employee): array => [$employee->id => $employee->fullName().' ('.$employee->employee_code.')'])->all())
                        ->placeholder(fn (CandidateJoining $record): string => ($manager = $record->managerOnJoining()) !== null ? $manager->fullName().' (from the requisition)' : 'Choose')
                        ->searchable(),
                    Select::make('shift_id')->label('Shift')
                        ->options(fn (): array => Shift::query()->where('is_active', true)->orderBy('name')->get()->mapWithKeys(fn (Shift $shift): array => [$shift->id => $shift->optionLabel()])->all())
                        ->placeholder(fn (CandidateJoining $record): string => ($shift = $record->workingShift()) !== null ? $shift->name.' (from the requisition)' : 'Choose')
                        ->searchable()->live(),
                    ...HumiqPlacementFields::employment(),
                ]),
            ...array_map(self::section(...), array_diff(array_keys(OnboardingSections::LABELS), [OnboardingSections::DOCUMENTS])),
        ]);
    }

    private static function section(string $section): Section
    {
        $box = Section::make(OnboardingSections::labels()[$section])->collapsible();

        if ($section === 'address') {
            return $box->schema([
                Section::make('Current')->statePath('address.current')->compact()->columns(['default' => 1, 'md' => 3])->schema(self::fields($section)),
                Toggle::make('same_address')->label('The permanent address is the same')->live(),
                Section::make('Permanent')->statePath('address.permanent')->compact()->columns(['default' => 1, 'md' => 3])->schema(self::fields($section))
                    ->visible(fn (Get $get): bool => ! $get('same_address')),
            ]);
        }

        if (! isset(OnboardingSections::ROWS[$section])) {
            return $box->statePath($section)->columns(['default' => 1, 'md' => 3])->schema(self::fields($section))
                ->description($section === 'statutory' ? 'Bank details are not collected here: the employee gives them to HR in HumIQ.' : null);
        }

        $rows = Repeater::make($section)->hiddenLabel()->defaultItems(0)->maxItems(OnboardingSections::MAX_ROWS)->reorderable(false)
            ->addActionLabel('Add '.OnboardingSections::ROWS[$section])->columns(['default' => 1, 'md' => 3])->schema(self::fields($section));

        return $box->schema($section === 'previous_employment' ? [
            Toggle::make('is_fresher')->label('This is their first job')->live(),
            $rows->visible(fn (Get $get): bool => ! $get('is_fresher')),
        ] : [$rows]);
    }

    /**
     * @return list<Field>
     */
    private static function fields(string $section): array
    {
        $fields = [];

        foreach (OnboardingSections::fields($section) as $name => $definition) {
            $options = fn (): array => OnboardingSections::options((string) $definition['options']);
            $field = match ($definition['type']) {
                'select' => Select::make($name)->options($options)->searchable(),
                'date' => DatePicker::make($name),
                'checkbox' => Checkbox::make($name)->inline(false),
                default => self::text($name)->datalist(isset($definition['options']) ? fn (): array => array_values($options()) : null),
            };

            $fields[] = $field->label($definition['label'])->markAsRequired($definition['required'] ?? false)->helperText($definition['help'] ?? null);
        }

        return $fields;
    }

    private static function text(string $name): TextInput
    {
        return match (OnboardingSections::nameKind($name)) {
            'person' => NameInput::make($name),
            'words' => NameInput::make($name)->words(),
            default => TextInput::make($name),
        };
    }
}
