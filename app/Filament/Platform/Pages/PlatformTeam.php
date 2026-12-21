<?php

namespace App\Filament\Platform\Pages;

use App\Enums\PlatformCapability;
use App\Enums\PlatformRole;
use App\Filament\Platform\Concerns\InteractsWithPlatform;
use App\Filament\Support\NameInput;
use App\Models\PlatformOperator;
use App\Models\User;
use App\Services\Platform\PlatformDirectory;
use App\Services\Platform\PlatformTeamService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Programme Phase 2 (PB-005): the platform team — who holds which platform role, granted and
 * revoked by an owner here (PlatformTeamService), attributed and audited. A platform role never
 * opens a tenant.
 */
class PlatformTeam extends Page implements HasTable
{
    use InteractsWithPlatform;
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'menu-people';

    protected static string|UnitEnum|null $navigationGroup = 'Platform';

    protected static ?int $navigationSort = 50;

    protected static ?string $title = 'Platform team';

    public static function canAccess(): bool
    {
        return self::allows(PlatformCapability::TeamManage);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => app(PlatformDirectory::class)->team())
            ->defaultSort('granted_at', 'desc')
            ->columns([
                TextColumn::make('user.name')->label('Person')->description(fn (PlatformOperator $record): ?string => $record->user?->email)->searchable(),
                TextColumn::make('role')->badge()->formatStateUsing(fn (PlatformRole $state): string => $state->label()),
                TextColumn::make('revoked_at')->label('Status')->badge()
                    ->state(fn (PlatformOperator $record): string => $record->isActive() ? ($record->user?->disabled_at !== null ? 'Identity disabled' : 'Active') : 'Revoked')
                    ->color(fn (string $state): string => $state === 'Active' ? 'success' : 'gray'),
                TextColumn::make('granted_at')->label('Granted')->dateTime(),
                TextColumn::make('reason')->limit(40)->tooltip(fn (PlatformOperator $record): ?string => $record->reason),
                TextColumn::make('revoked_reason')->label('Revoked because')->limit(40)->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('role')->options(self::roleOptions()),
                TernaryFilter::make('current')->label('Current roles only')->default(true)
                    ->queries(true: fn ($query) => $query->whereNull('revoked_at'), false: fn ($query) => $query->whereNotNull('revoked_at')),
            ])
            ->headerActions([
                Action::make('grant')
                    ->label('Grant a role')
                    ->icon('heroicon-o-user-plus')
                    ->modalDescription('The person signs in at the platform sign-in page. New to Recruitment Edge? Their identity is created without a password: they choose one with "Forgot password", then set up two-factor authentication. A platform role never opens any tenant.')
                    ->schema([
                        TextInput::make('email')->email()->required()->maxLength(255),
                        NameInput::make('name')->helperText('Used only when the identity is new.'),
                        Select::make('role')->options(self::roleOptions())->required(),
                        Textarea::make('reason')->required()->maxLength(255),
                    ])
                    ->action(fn (array $data) => self::perform(fn (User $operator) => app(PlatformTeamService::class)->add((string) $data['email'], (string) ($data['name'] ?? ''), PlatformRole::from((string) $data['role']), (string) $data['reason'], $operator), 'Role granted')),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->label('Revoke')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('The person loses this role at once; a session that relied on it is signed out on its next request.')
                    ->visible(fn (PlatformOperator $record): bool => $record->isActive() && $record->user_id !== self::signedIn()?->getKey())
                    ->schema([Textarea::make('reason')->required()->maxLength(255)])
                    ->action(fn (PlatformOperator $record, array $data) => self::perform(fn (User $operator) => app(PlatformTeamService::class)->revoke($record->user, $record->role, (string) $data['reason'], $operator), 'Role revoked')),
            ])
            ->recordUrl(null);
    }

    /**
     * @return array<string, string>
     */
    private static function roleOptions(): array
    {
        return collect(PlatformRole::cases())->mapWithKeys(fn (PlatformRole $role): array => [$role->value => $role->label()])->all();
    }
}
