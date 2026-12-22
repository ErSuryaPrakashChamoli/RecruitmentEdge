<?php

namespace App\Filament\Resources\SigningAuthorities;

use App\Filament\Resources\SigningAuthorities\Pages\ManageSigningAuthorities;
use App\Filament\Support\NameInput;
use App\Models\OfferLetterTemplate;
use App\Models\SigningAuthority;
use App\Services\SignaturePicture;
use App\Services\Tenancy\TenantStorage;
use BackedEnum;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use UnitEnum;

/**
 * The people who sign offer letters for the company. A letter says how many of them sign and who they usually are.
 */
class SigningAuthorityResource extends Resource
{
    protected static ?string $model = SigningAuthority::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPencilSquare;

    protected static string|UnitEnum|null $navigationGroup = 'Templates & Setup';

    protected static ?int $navigationSort = 21;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components(self::fields());
    }

    /**
     * @return array<int, Field>
     */
    public static function fields(): array
    {
        return [
            NameInput::make('name')->label('Name')->required(),
            TextInput::make('designation')
                ->label('Designation')
                ->placeholder('e.g. Head of HR')
                ->helperText('As it stands under the signature.')
                ->required()
                ->maxLength(255),
            FileUpload::make('signature_path')
                ->label('Signature')
                ->helperText('A photo or scan of the signature in dark ink on white paper, or a PNG. It goes into every letter this person signs, so add it only with their agreement.')
                ->disk('local')
                ->visibility('private')
                ->directory(fn (): string => TenantStorage::path(SigningAuthority::FILE_DIRECTORY))
                ->acceptedFileTypes(SignaturePicture::MIMES)
                ->maxSize(SignaturePicture::MAX_KB)
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value instanceof TemporaryUploadedFile) {
                        try {
                            SignaturePicture::prepare((string) $value->getRealPath());
                        } catch (DomainException $problem) {
                            $fail($problem->getMessage());
                        }
                    }
                })
                ->saveUploadedFileUsing(fn (TemporaryUploadedFile $file): string => SignaturePicture::store((string) $file->getRealPath()))
                ->required(),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('designation')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('letters')
                    ->label('Usually signs')
                    ->state(fn (SigningAuthority $record): array => $record->letters()->pluck('name')->all())
                    ->listWithLineBreaks()
                    ->placeholder('No letter yet'),
                IconColumn::make('has_signature')
                    ->label('Signature')
                    ->state(fn (SigningAuthority $record): bool => $record->hasSignature())
                    ->boolean(),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Active'),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('deactivateSigningAuthority')
                    ->label('Deactivate')
                    ->icon('heroicon-o-pause-circle')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription(function (SigningAuthority $record): string {
                        $letters = $record->letters()->map(fn (OfferLetterTemplate $letter): string => "\"{$letter->name}\"")->join(', ', ' and ');

                        return 'Letters already sent stay as they are. New letters can no longer be signed by this person.'
                            .($letters !== '' ? " Choose somebody else in {$letters}; until then each offer with it asks who signs." : '');
                    })
                    ->visible(fn (SigningAuthority $record): bool => $record->is_active && (bool) auth()->user()?->can('update', $record))
                    ->action(function (SigningAuthority $record): void {
                        $record->update(['is_active' => false]);
                        Notification::make()->title('Signing authority deactivated')->success()->send();
                    }),
                Action::make('activateSigningAuthority')
                    ->label('Activate')
                    ->icon('heroicon-o-play-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (SigningAuthority $record): bool => ! $record->is_active && (bool) auth()->user()?->can('update', $record))
                    ->action(function (SigningAuthority $record): void {
                        $record->update(['is_active' => true]);
                        Notification::make()->title('Signing authority activated')->success()->send();
                    }),
            ])
            ->toolbarActions([])
            ->emptyStateHeading('Nobody can sign yet')
            ->emptyStateDescription('Add the people who sign offer letters for the company, with their designation and signature.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageSigningAuthorities::route('/'),
        ];
    }
}
