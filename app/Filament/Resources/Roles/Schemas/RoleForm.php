<?php

namespace App\Filament\Resources\Roles\Schemas;

use App\Filament\Support\PermissionGuide;
use App\Models\Role;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Permission\Models\Permission;

/**
 * Phase 8.4: the chosen permissions are handed to RoleAssignmentService, which refuses permissions the editor does not
 * hold and any change to a protected role's permissions. A role's key (its identity) is never editable.
 *
 * The permissions are shown by area of work (PermissionGuide), each with a short name and one line on what it allows,
 * and every area says how many of its permissions the role has. The ticks live under permission_groups.{area}; the
 * pages turn them back into one list of ids with permissionIdsFrom() and fill them with permissionState().
 */
class RoleForm
{
    public const string PERMISSIONS = 'permission_groups';

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->scopedUnique(ignoreRecord: true, modifyQueryUsing: fn (Builder $query) => $query->forCurrentTenant()),
                TextInput::make('key')
                    ->label('Key')
                    ->disabled()
                    ->dehydrated(false)
                    ->helperText('The role\'s permanent identity. Renaming the role never changes it.')
                    ->visibleOn(['edit', 'view']),
                Section::make('Permissions')
                    ->description(fn (?Role $record): string => $record?->is_protected
                        ? 'This role is protected: its permissions cannot be changed here.'
                        : 'Ticked means the role has it. You can only give a role permissions you hold yourself.')
                    ->afterHeader([
                        self::givenBadge(
                            count(self::permissionNames()),
                            fn (Get $get): int => count(self::permissionIdsFrom([self::PERMISSIONS => $get(self::PERMISSIONS) ?? []]) ?? []),
                        ),
                    ])
                    ->columnSpanFull()
                    ->schema(self::areaSections()),
            ]);
    }

    /**
     * The form state for a role: the ids of the permissions it holds, sorted into their areas.
     *
     * @return array<string, list<string>>
     */
    public static function permissionState(?Role $role): array
    {
        return PermissionGuide::sortIntoAreas(self::permissionNames(), $role?->permissions()->pluck('id')->all() ?? []);
    }

    /**
     * The permission ids ticked in the form, or null when the lists were not sent (protected role).
     *
     * @param  array<string, mixed>  $data
     * @return list<string>|null
     */
    public static function permissionIdsFrom(array $data): ?array
    {
        return PermissionGuide::chosenPermissionIds($data, self::PERMISSIONS);
    }

    /**
     * @return array<int, Section>
     */
    private static function areaSections(): array
    {
        $sections = [];

        foreach (PermissionGuide::areas(self::permissionNames()) as $areaKey => $area) {
            $statePath = self::PERMISSIONS.'.'.$areaKey;

            $sections[] = Section::make($area['label'])
                ->afterHeader([
                    self::givenBadge(
                        count($area['options']),
                        fn (Get $get): int => count((array) ($get($statePath) ?? [])),
                    ),
                ])
                ->compact()
                ->collapsible()
                ->schema([
                    CheckboxList::make($statePath)
                        ->hiddenLabel()
                        ->options($area['options'])
                        ->descriptions($area['descriptions'])
                        ->allowHtml()
                        ->disabled(fn (?Role $record): bool => (bool) $record?->is_protected)
                        ->bulkToggleable()
                        ->live()
                        ->columns(['default' => 1, 'md' => 2, 'xl' => 3]),
                ]);
        }

        return $sections;
    }

    /**
     * "3 of 6 given": green when the role has every permission counted, grey when it has none.
     *
     * @param  Closure(Get): int  $givenCount
     */
    private static function givenBadge(int $total, Closure $givenCount): Text
    {
        return Text::make(function (Get $get) use ($total, $givenCount): string {
            $given = $givenCount($get);

            return match (true) {
                $given === 0 => 'None given',
                $given >= $total => "All {$total} given",
                default => "{$given} of {$total} given",
            };
        })
            ->badge()
            ->color(function (Get $get) use ($total, $givenCount): string {
                $given = $givenCount($get);

                return match (true) {
                    $given === 0 => 'gray',
                    $given >= $total => 'success',
                    default => 'primary',
                };
            });
    }

    /**
     * Every permission, id => name, read once per request.
     *
     * @return array<int, string>
     */
    private static function permissionNames(): array
    {
        return once(fn (): array => Permission::query()->orderBy('name')->pluck('name', 'id')->all());
    }
}
