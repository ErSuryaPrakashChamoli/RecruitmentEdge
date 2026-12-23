<?php

namespace App\Filament\Resources\ConsultantCategories;

use App\Filament\Resources\ConsultantCategories\Pages\ManageConsultantCategories;
use App\Filament\Support\NameInput;
use App\Models\ConsultantCategory;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * The categories independent consultants are engaged in, with their targets and referral fees: what a consultant's
 * engagement letter names for the person, and lists in full in its Annexure A.
 */
class ConsultantCategoryResource extends Resource
{
    protected static ?string $model = ConsultantCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|UnitEnum|null $navigationGroup = 'Templates & Setup';

    protected static ?int $navigationSort = 22;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components(self::fields());
    }

    /**
     * @return array<int, Field|Grid>
     */
    public static function fields(): array
    {
        return [
            NameInput::make('name')
                ->words()
                ->label('Category')
                ->placeholder('e.g. Silver Partner')
                ->required()
                ->maxLength(100)
                ->scopedUnique(ignoreRecord: true),
            TextInput::make('description')
                ->label('Description')
                ->placeholder('e.g. Individual lead partner')
                ->helperText('Stands beside the category in Annexure A.')
                ->maxLength(255),
            Grid::make(3)->schema([
                TextInput::make('target')
                    ->label('Target')
                    ->placeholder('e.g. 25')
                    ->required()
                    ->maxLength(60),
                TextInput::make('target_unit')
                    ->label('Counted in')
                    ->placeholder('e.g. qualified leads')
                    ->required()
                    ->maxLength(100),
                Select::make('target_period')
                    ->label('Per')
                    ->options(array_combine(array_keys(ConsultantCategory::PERIODS), array_map(strtolower(...), ConsultantCategory::PERIODS)))
                    ->default('month')
                    ->native(false)
                    ->required(),
            ]),
            TextInput::make('qualifying_basis')
                ->label('What counts towards the target')
                ->placeholder('e.g. Leads logged in with consent and passing the first check')
                ->required()
                ->maxLength(255),
            Grid::make(2)->schema([
                TextInput::make('referral_fee')
                    ->label('Referral fee')
                    ->placeholder('e.g. 500, or 0.5% of the disbursed amount')
                    ->helperText('As the letter should say it, with the currency.')
                    ->required()
                    ->maxLength(100),
                TextInput::make('referral_fee_basis')
                    ->label('Paid')
                    ->placeholder('e.g. per disbursed loan')
                    ->required()
                    ->maxLength(150),
            ]),
            TextInput::make('sort_order')
                ->label('Place in the letter\'s list')
                ->helperText('Annexure A lists the active categories from the lowest number up.')
                ->integer()
                ->minValue(0)
                ->maxValue(999)
                ->default(0)
                ->required(),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Category')
                    ->description(fn (ConsultantCategory $record): ?string => $record->description)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('target')
                    ->label('Target')
                    ->state(fn (ConsultantCategory $record): string => $record->targetInWords())
                    ->description(fn (ConsultantCategory $record): string => $record->qualifying_basis),
                TextColumn::make('referral_fee')
                    ->label('Referral fee')
                    ->description(fn (ConsultantCategory $record): string => $record->referral_fee_basis),
                TextColumn::make('sort_order')
                    ->label('Place in letter')
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Active'),
            ])
            ->recordActions([
                EditAction::make()
                    ->modalDescription('Offers already released keep the letter they went out with. Letters made from now on say what you save here.'),
                Action::make('deactivateConsultantCategory')
                    ->label('Deactivate')
                    ->icon('heroicon-o-pause-circle')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription('It can no longer be chosen for an offer, and new letters leave it out of their list of categories. Offers that have it keep it.')
                    ->visible(fn (ConsultantCategory $record): bool => $record->is_active && (bool) auth()->user()?->can('update', $record))
                    ->action(function (ConsultantCategory $record): void {
                        $record->update(['is_active' => false]);
                        Notification::make()->title('Consultant category deactivated')->success()->send();
                    }),
                Action::make('activateConsultantCategory')
                    ->label('Activate')
                    ->icon('heroicon-o-play-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (ConsultantCategory $record): bool => ! $record->is_active && (bool) auth()->user()?->can('update', $record))
                    ->action(function (ConsultantCategory $record): void {
                        $record->update(['is_active' => true]);
                        Notification::make()->title('Consultant category activated')->success()->send();
                    }),
            ])
            ->toolbarActions([])
            ->emptyStateHeading('No consultant categories yet')
            ->emptyStateDescription('Add the categories consultants are engaged in, each with its target and referral fee. The consultant engagement letter lists them in its Annexure A.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageConsultantCategories::route('/'),
        ];
    }
}
