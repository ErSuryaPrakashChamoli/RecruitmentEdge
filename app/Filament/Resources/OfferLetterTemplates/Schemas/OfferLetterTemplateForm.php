<?php

namespace App\Filament\Resources\OfferLetterTemplates\Schemas;

use App\Enums\OfferLetterDesign;
use App\Enums\OfferLetterTemplateFormat;
use App\Enums\OfferLetterType;
use App\Filament\Resources\OfferLetterTemplates\Actions\OfferLetterTemplateActions;
use App\Filament\Support\LetterDetailFields;
use App\Filament\Support\PositionFields;
use App\Models\OfferLetterTemplate;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\LetterLogo;
use App\Services\OfferLetterDetails;
use App\Services\OfferLetterRenderer;
use App\Services\Tenancy\TenantStorage;
use Closure;
use DomainException;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class OfferLetterTemplateForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Template')
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255),
                        Toggle::make('is_default')
                            ->label('Default template')
                            ->helperText('For every employment offer whose position has no letter of its own. Only one template can be the default.')
                            ->visible(fn (Get $get): bool => OfferLetterType::of($get('letter_type')) === OfferLetterType::Employment)
                            ->inline(false),
                        Toggle::make('is_active')
                            ->label('Active')
                            ->default(true)
                            ->disabled(fn (?OfferLetterTemplate $record): bool => (bool) $record?->is_system)
                            ->helperText(fn (?OfferLetterTemplate $record): ?string => $record?->is_system
                                ? 'The standard offer letter is always active and cannot be deleted.'
                                : null)
                            ->inline(false),
                        Radio::make('letter_type')
                            ->label('Letter type')
                            ->options(OfferLetterType::options())
                            ->descriptions(OfferLetterType::descriptions())
                            ->default(OfferLetterType::Employment->value)
                            ->disabled(fn (?OfferLetterTemplate $record): bool => (bool) $record?->is_system)
                            ->helperText('The recruiter chooses the type first, then a letter of that type.')
                            ->required()
                            ->live()
                            ->columnSpan(2),
                        Select::make('humiq_company_code')
                            ->label('Usually issued by')
                            ->options(fn (): array => app(HumiqCatalogues::class)->lists()?->options('company') ?? [])
                            ->visible(fn (): bool => (app(HumiqCatalogues::class)->lists()?->entries('company') ?? []) !== [])
                            ->placeholder('Chosen on each offer')
                            ->helperText('The company from HumIQ\'s list whose name the letter carries. The recruiter can choose another one for a person.')
                            ->searchable(),
                        Radio::make('format')
                            ->label('Maintained as')
                            ->options(collect(OfferLetterTemplateFormat::cases())->mapWithKeys(fn (OfferLetterTemplateFormat $format) => [$format->value => $format->label()]))
                            ->default(OfferLetterTemplateFormat::RichText->value)
                            ->disabled(fn (?OfferLetterTemplate $record): bool => (bool) $record?->is_system)
                            ->required()
                            ->live()
                            ->columnSpan(2),
                        Toggle::make('attach_breakup')
                            ->label('Add the salary breakup')
                            ->helperText('As an annexure on a page of its own. Not added when the letter has the "Salary breakup" or "Annexure A" tag.')
                            ->default(true)
                            ->visible(fn (Get $get): bool => OfferLetterType::of($get('letter_type')) === OfferLetterType::Employment)
                            ->inline(false),
                    ]),
                PositionFields::section('Who gets this letter', 'letter'),
                Section::make('Usual details')
                    ->description('Fill these in once. They go into every offer with this letter, where its text has the tag. For one person they can be changed on the offer.')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->columnSpanFull()
                    ->collapsible()
                    ->collapsed(fn (?OfferLetterTemplate $record): bool => app(OfferLetterDetails::class)->usedBy($record) === [])
                    ->schema(LetterDetailFields::forTemplate()),
                Section::make('Who signs for the company')
                    ->description('Their name, designation and signature go into the letter when the offer is released. For one person somebody else can be chosen on the offer.')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->columnSpanFull()
                    ->schema([
                        ...LetterDetailFields::signaturesForTemplate(),
                        Text::make('This letter has no place to sign, so the signatures stand at its end. To choose the place, put the "Signatures of both sides" tag into the letter.')
                            ->visible(fn (Get $get, ?OfferLetterTemplate $record): bool => (int) $get('company_signatures') > 0 && ! app(OfferLetterDetails::class)->hasPlaceToSign($record))
                            ->columnSpanFull(),
                    ]),
                Section::make('How it looks')
                    ->columns(['default' => 1, 'md' => 2])
                    ->columnSpanFull()
                    ->schema([
                        FileUpload::make('logo_path')
                            ->label('Company logo')
                            ->helperText('A PNG, JPEG or WebP picture. It stands where the letter has the "Company logo" tag, or else at the top of the first page. In the letterhead design it is in the header of every page.')
                            ->disk('local')
                            ->visibility('private')
                            ->directory(fn (): string => TenantStorage::path(OfferLetterTemplate::LOGO_AREA))
                            ->acceptedFileTypes(LetterLogo::MIMES)
                            ->maxSize(LetterLogo::MAX_KB)
                            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if ($value instanceof TemporaryUploadedFile) {
                                    try {
                                        LetterLogo::prepare((string) $value->getRealPath());
                                    } catch (DomainException $problem) {
                                        $fail($problem->getMessage());
                                    }
                                }
                            })
                            ->saveUploadedFileUsing(fn (TemporaryUploadedFile $file): string => LetterLogo::store((string) $file->getRealPath()))
                            ->preventFilePathTampering(allowFilePathUsing: OfferLetterTemplateActions::storedByThisPage()),
                        Toggle::make('watermark')
                            ->label('Watermark')
                            ->helperText('The company\'s name and "CONFIDENTIAL", light grey and slanting, again and again across every page.')
                            ->default(true)
                            ->inline(false),
                        Radio::make('design')
                            ->label('Design')
                            ->visible(fn (Get $get): bool => self::format($get) === OfferLetterTemplateFormat::RichText)
                            ->options(collect(OfferLetterDesign::cases())->mapWithKeys(fn (OfferLetterDesign $design) => [$design->value => $design->label()]))
                            ->descriptions(collect(OfferLetterDesign::cases())->mapWithKeys(fn (OfferLetterDesign $design) => [$design->value => $design->description()]))
                            ->default(OfferLetterDesign::Plain->value)
                            ->required(fn (Get $get): bool => self::format($get) === OfferLetterTemplateFormat::RichText)
                            ->live(),
                        TextInput::make('footer')
                            ->label('Footer')
                            ->placeholder('e.g. your tagline, or "Confidential"')
                            ->maxLength(150)
                            ->visible(fn (Get $get): bool => self::format($get) === OfferLetterTemplateFormat::RichText && in_array($get('design'), [OfferLetterDesign::Letterhead, OfferLetterDesign::Letterhead->value], true)),
                    ]),
                RichEditor::make('body')
                    ->label('Letter')
                    ->mergeTags(OfferLetterRenderer::MERGE_TAGS)
                    ->helperText('Insert merge tags such as Candidate name, Designation or Offered CTC from the editor — each offer fills them in when its letter is generated.')
                    ->visible(fn (Get $get): bool => self::format($get) === OfferLetterTemplateFormat::RichText)
                    ->required(fn (Get $get): bool => self::format($get) === OfferLetterTemplateFormat::RichText)
                    ->columnSpanFull(),
                OfferLetterTemplateActions::wordFileUpload('file_path')
                    ->helperText(fn (): Htmlable => OfferLetterTemplateActions::withGuideLink('Write the letter in Word with placeholders such as ${candidate_name}; the %s lists every one. Later, use "Download Word File" to edit it and "Upload New Version" to replace it.'))
                    ->visible(fn (Get $get): bool => self::format($get) === OfferLetterTemplateFormat::Word)
                    ->required(fn (Get $get): bool => self::format($get) === OfferLetterTemplateFormat::Word)
                    ->columnSpanFull(),
            ]);
    }

    /**
     * The form state holds either the enum (a loaded record) or its raw value (a user's choice).
     */
    private static function format(Get $get): ?OfferLetterTemplateFormat
    {
        $state = $get('format');

        return $state instanceof OfferLetterTemplateFormat ? $state : OfferLetterTemplateFormat::tryFrom((string) $state);
    }
}
