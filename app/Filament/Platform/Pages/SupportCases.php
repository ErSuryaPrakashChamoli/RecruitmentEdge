<?php

namespace App\Filament\Platform\Pages;

use App\Enums\PlatformCapability;
use App\Enums\SupportCaseStatus;
use App\Enums\SupportModule;
use App\Enums\SupportSeverity;
use App\Filament\Platform\Concerns\InteractsWithPlatform;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Platform\PlatformDirectory;
use App\Services\Platform\SupportCaseService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Programme Phase 3 (PB-015): customer issues from report to verified fix. Diagnostics stay
 * read-only (the tenant's Health tab; a tenant-approved support grant for anything more); a case
 * never holds a customer's password or one-time code. SupportCaseService decides everything.
 */
class SupportCases extends Page implements HasTable
{
    use InteractsWithPlatform;
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static string|UnitEnum|null $navigationGroup = 'Support';

    protected static ?string $title = 'Support cases';

    public static function canAccess(): bool
    {
        return self::allows(PlatformCapability::SupportCasesManage);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => app(PlatformDirectory::class)->supportCases())
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('id')->label('Case')->formatStateUsing(fn (SupportCase $record): string => $record->reference()),
                TextColumn::make('title')->searchable()->limit(50)->description(fn (SupportCase $record): string => $record->module->label()),
                TextColumn::make('tenant.name')->label('Tenant')->placeholder('Platform-wide')->description(fn (SupportCase $record): ?string => $record->tenant?->slug),
                TextColumn::make('severity')->badge()->formatStateUsing(fn (SupportSeverity $state): string => str($state->label())->before(' —')->toString())->color(fn (SupportSeverity $state): string => $state->color()),
                TextColumn::make('status')->badge()->formatStateUsing(fn (SupportCaseStatus $state): string => $state->label())->color(fn (SupportCaseStatus $state): string => $state->color()),
                TextColumn::make('assignee.name')->label('Assigned to')->placeholder('Nobody'),
                TextColumn::make('fix_version')->label('Fixed in')->placeholder('—'),
                TextColumn::make('updated_at')->label('Updated')->since(),
            ])
            ->filters([
                TernaryFilter::make('open')->label('Open cases only')->default(true)
                    ->queries(true: fn ($query) => $query->whereNotIn('status', [SupportCaseStatus::Resolved->value, SupportCaseStatus::Closed->value]), false: fn ($query) => $query->whereIn('status', [SupportCaseStatus::Resolved->value, SupportCaseStatus::Closed->value])),
                SelectFilter::make('severity')->options(self::options(SupportSeverity::cases())),
                SelectFilter::make('module')->options(self::options(SupportModule::cases())),
            ])
            ->headerActions([
                Action::make('open')
                    ->label('Open a case')
                    ->icon('heroicon-o-plus')
                    ->modalDescription('Never ask the customer for a password or a one-time code. Investigate with the tenant\'s Health tab; anything more needs a support grant the tenant approves.')
                    ->schema([
                        Select::make('tenant_id')->label('Tenant')->options(fn (): array => app(PlatformDirectory::class)->tenantOptions())->searchable()->placeholder('Platform-wide'),
                        TextInput::make('title')->required()->maxLength(200),
                        Select::make('module')->options(self::options(SupportModule::cases()))->required(),
                        Select::make('severity')->options(self::options(SupportSeverity::cases()))->required(),
                        TextInput::make('reporter')->label('Reported by')->maxLength(255),
                        Textarea::make('description')->required()->rows(4),
                        Textarea::make('reproduction_steps')->label('Steps to reproduce')->rows(3),
                    ])
                    ->action(fn (array $data) => self::perform(fn (User $operator) => app(SupportCaseService::class)->open($data, $operator), 'Case opened')),
            ])
            ->recordActions([
                Action::make('view')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->modalHeading(fn (SupportCase $record): string => "{$record->reference()} · {$record->title}")
                    ->modalSubmitAction(false)
                    ->schema([
                        TextEntry::make('description')->columnSpanFull(),
                        TextEntry::make('reproduction_steps')->label('Steps to reproduce')->placeholder('—')->columnSpanFull(),
                        TextEntry::make('diagnostics')->placeholder('—')->columnSpanFull(),
                        TextEntry::make('resolution')->placeholder('—')->columnSpanFull(),
                        TextEntry::make('reporter')->label('Reported by')->placeholder('—'),
                        TextEntry::make('opener.name')->label('Opened by')->placeholder('—'),
                        TextEntry::make('verifier.name')->label('Verified by')->placeholder('Not verified'),
                    ]),
                Action::make('progress')
                    ->label('Update')
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (SupportCase $record): bool => $record->status !== SupportCaseStatus::Closed)
                    ->fillForm(fn (SupportCase $record): array => ['status' => $record->status->value, 'severity' => $record->severity->value, 'assigned_to' => $record->assigned_to, 'fix_version' => $record->fix_version])
                    ->schema([
                        Select::make('status')->options(self::options(array_filter(SupportCaseStatus::cases(), fn (SupportCaseStatus $status): bool => $status !== SupportCaseStatus::Closed)))->required(),
                        Select::make('severity')->options(self::options(SupportSeverity::cases()))->required(),
                        Select::make('assigned_to')->label('Assigned to')->options(fn (): array => app(PlatformDirectory::class)->supportAssigneeOptions()),
                        Textarea::make('reproduction_steps')->label('Steps to reproduce (replace)')->rows(3),
                        Textarea::make('diagnostics')->label('Diagnostics (replace) — never passwords, codes or secrets')->rows(3),
                        Textarea::make('resolution')->label('Resolution (replace)')->rows(3),
                        TextInput::make('fix_version')->label('Fixed in version')->maxLength(60),
                        Textarea::make('note')->label('What was done')->helperText('Visible to the customer\'s administrators in their audit log.')->required()->maxLength(255),
                    ])
                    ->action(fn (SupportCase $record, array $data) => self::perform(fn (User $operator) => app(SupportCaseService::class)->update($record, $data, (string) $data['note'], $operator), 'Case updated')),
                Action::make('verify')
                    ->label('Verify fix')
                    ->color('success')
                    ->visible(fn (SupportCase $record): bool => in_array($record->status, [SupportCaseStatus::AwaitingVerification, SupportCaseStatus::Resolved], true) && $record->verified_at === null)
                    ->schema([Textarea::make('note')->label('How it was verified')->helperText('Visible to the customer\'s administrators in their audit log.')->required()->maxLength(255)])
                    ->action(fn (SupportCase $record, array $data) => self::perform(fn (User $operator) => app(SupportCaseService::class)->verify($record, (string) $data['note'], $operator), 'Fix verified')),
                Action::make('close')
                    ->label('Close')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->visible(fn (SupportCase $record): bool => $record->status !== SupportCaseStatus::Closed)
                    ->schema([
                        Checkbox::make('without_fix')->label('Closes without a fix (answered, duplicate, not reproducible)'),
                        Textarea::make('note')->label('Why it can close')->required()->maxLength(255),
                    ])
                    ->action(fn (SupportCase $record, array $data) => self::perform(fn (User $operator) => app(SupportCaseService::class)->close($record, (string) $data['note'], $operator, (bool) ($data['without_fix'] ?? false)), 'Case closed')),
            ])
            ->recordUrl(null);
    }

    /**
     * @param  array<int, SupportCaseStatus|SupportSeverity|SupportModule>  $cases
     * @return array<string, string>
     */
    private static function options(array $cases): array
    {
        return collect($cases)->mapWithKeys(fn (SupportCaseStatus|SupportSeverity|SupportModule $case): array => [$case->value => $case->label()])->all();
    }
}
