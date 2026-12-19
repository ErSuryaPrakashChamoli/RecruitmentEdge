<?php

namespace App\Filament\Resources\Employees\Schemas;

use App\Enums\EmployeeStatus;
use App\Filament\Support\ActiveMasterDataOptions;
use App\Models\Employee;
use App\Models\User;
use App\Services\HierarchyService;
use App\Services\Tenancy\TenantStorage;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class EmployeeForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Person')
                    ->description('Who they are and how to reach them.')
                    ->icon('heroicon-o-user-circle')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema([
                        TextInput::make('first_name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('last_name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('employee_code')
                            ->required()
                            ->maxLength(255)
                            ->scopedUnique(ignoreRecord: true),
                        TextInput::make('email')
                            ->email()
                            ->maxLength(255)
                            ->scopedUnique(ignoreRecord: true),
                        TextInput::make('mobile')
                            ->tel()
                            ->maxLength(20),
                        FileUpload::make('photo_path')
                            ->label('Photo')
                            ->image()
                            ->avatar()
                            // Phase 8.10 (P810-SEC-002): raster only (after avatar(), which resets the types to image/*).
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                            // SaaS-5 (S1-06): private; a photo not yet moved stays readable where it is.
                            ->disk(fn (?Employee $record): string => Employee::photoDisk($record?->photo_path))
                            ->visibility('private')
                            ->directory(fn (): string => TenantStorage::path('employee-photos')),
                    ]),
                Section::make('Role & reporting')
                    ->description('Where they work and who they report to. A manager sees the work of everyone below them.')
                    ->icon('heroicon-o-building-office-2')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema([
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
                            ->searchable()
                            ->preload(),
                        // Phase 8.4: a plain option list — the page hands the choice to
                        // HierarchyIntegrityService; a relationship field would write it directly.
                        // Organisation configurability §1.4.2: searched on the server over every assignable
                        // manager (the preloaded list used to stop at 500 people).
                        Select::make('reports_to_id')
                            ->label('Reports To')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search, ?Employee $record): array => self::searchManagers($search, $record))
                            ->getOptionLabelUsing(fn (mixed $value): ?string => ($manager = Employee::query()->withTrashed()->find($value)) !== null ? self::managerLabel($manager) : null)
                            ->helperText('Type a name or employee code. Current employees in your hierarchy; nobody in this employee\'s own reporting line can be chosen.'),
                        TextInput::make('category')
                            ->maxLength(255),
                        TextInput::make('level')
                            ->maxLength(255),
                    ]),
                Section::make('Employment')
                    ->description('When they joined and whether they work here now.')
                    ->icon('heroicon-o-briefcase')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema([
                        DatePicker::make('date_of_joining'),
                        Select::make('status')
                            ->options(self::statusOptions())
                            ->default(EmployeeStatus::Active)
                            ->required()
                            ->disabled()
                            ->dehydrated(fn (string $operation): bool => $operation === 'create')
                            ->helperText('Changed with the Deactivate / Reactivate actions and separations — access follows employment.'),
                    ]),
            ]);
    }

    /**
     * Phase 8.4: current employees inside the editor's hierarchy, never someone in this employee's
     * own reporting line (HierarchyIntegrityService re-checks all of it on save).
     *
     * @param  Builder<Employee>  $query
     * @return Builder<Employee>
     */
    private static function assignableManagers(Builder $query, ?Employee $record): Builder
    {
        $actor = auth()->user();
        $visible = $actor instanceof User ? app(HierarchyService::class)->visibleEmployeeIdsFor($actor) : collect();

        return $query
            ->whereKeyNot($record?->id)
            ->where('employees.status', EmployeeStatus::Active->value)
            ->when($visible !== null, fn (Builder $scoped) => $scoped->whereIn('employees.id', $visible))
            ->when($record !== null, fn (Builder $scoped) => $scoped->whereNotIn('employees.id', app(HierarchyService::class)->descendantIdsOf($record->id)));
    }

    /**
     * Assignable managers matching every typed word in the first name, last name or employee code.
     *
     * @return array<int, string>
     */
    private static function searchManagers(string $search, ?Employee $record): array
    {
        $query = self::assignableManagers(Employee::query(), $record);

        foreach (array_filter(preg_split('/\s+/', trim($search)) ?: []) as $word) {
            $query->where(fn (Builder $matches) => $matches
                ->where('first_name', 'like', "%{$word}%")
                ->orWhere('last_name', 'like', "%{$word}%")
                ->orWhere('employee_code', 'like', "%{$word}%"));
        }

        return $query->orderBy('first_name')->orderBy('last_name')->limit(50)->get()
            ->mapWithKeys(fn (Employee $manager): array => [$manager->id => self::managerLabel($manager)])
            ->all();
    }

    private static function managerLabel(Employee $manager): string
    {
        return $manager->fullName().' ('.$manager->employee_code.')';
    }

    /**
     * @return array<string, string>
     */
    private static function statusOptions(): array
    {
        return collect(EmployeeStatus::cases())
            ->mapWithKeys(fn (EmployeeStatus $status) => [$status->value => $status->label()])
            ->all();
    }
}
