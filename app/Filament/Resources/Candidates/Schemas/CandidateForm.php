<?php

namespace App\Filament\Resources\Candidates\Schemas;

use App\Enums\SalaryBasis;
use App\Filament\Resources\Candidates\Pages\CreateCandidate;
use App\Filament\Support\ActiveMasterDataOptions;
use App\Filament\Support\ProfileOptionSelect;
use App\Models\Candidate;
use App\Models\Employee;
use App\Services\ExperienceDuration;
use App\Services\Tenancy\TenantStorage;
use Closure;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\FusedGroup;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Livewire\Component as LivewireComponent;

/**
 * The candidate profile. Everything a recruiter needs to shortlist is required (owner, 2026-12-18):
 * contact, education, current role, experience in years and months, monthly salary with its basis
 * (CTC or net pay), notice period, skills and the resume (PDF, Word or a photo of it).
 */
class CandidateForm
{
    /**
     * Resume formats: documents and the photos/scans recruiters receive on WhatsApp.
     *
     * @var list<string>
     */
    public const RESUME_TYPES = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'image/jpeg',
        'image/png',
    ];

    /**
     * @var array<int, string>
     */
    public const NOTICE_PERIODS = [
        0 => 'Immediate joiner',
        7 => '7 days',
        15 => '15 days',
        30 => '30 days',
        45 => '45 days',
        60 => '60 days',
        90 => '90 days',
        120 => 'More than 90 days',
    ];

    private const string RELEVANT_EXPERIENCE_MESSAGE = 'Relevant experience cannot be more than total experience.';

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Contact details')
                    ->description('How to reach the candidate. Mobile and email are also used to spot duplicates.')
                    ->icon('heroicon-o-user-circle')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema([
                        TextInput::make('candidate_code')
                            ->disabled()
                            ->dehydrated(false)
                            ->hidden(fn (string $operation): bool => $operation === 'create'),
                        TextInput::make('full_name')
                            ->label('Full name')
                            ->placeholder('As on the resume')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('mobile')
                            ->tel()
                            ->placeholder('10-digit mobile number')
                            ->required()
                            ->maxLength(20),
                        TextInput::make('email')
                            ->label('Email ID')
                            ->email()
                            ->placeholder('name@example.com')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('alternate_mobile')
                            ->label('Alternate mobile')
                            ->tel()
                            ->maxLength(20),
                        ProfileOptionSelect::city('current_city')
                            ->label('Current city')
                            ->required(),
                        ProfileOptionSelect::city('location')
                            ->label('Preferred job location'),
                    ]),
                Section::make('Education & current role')
                    ->icon('heroicon-o-academic-cap')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema([
                        ProfileOptionSelect::qualification()
                            ->label('Highest qualification')
                            ->required(),
                        TextInput::make('current_company')
                            ->label('Current company')
                            ->placeholder('Write "Fresher" if not working')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('current_designation')
                            ->label('Current designation')
                            ->placeholder('Write "Fresher" if not working')
                            ->required()
                            ->maxLength(255),
                    ]),
                Section::make('Experience, salary & availability')
                    ->description('Enter salaries per month and say whether the figure is CTC or net (in-hand) pay.')
                    ->icon('heroicon-o-briefcase')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema([
                        ...self::experienceFields('total_experience', 'Total experience', mustCover: 'relevant_experience'),
                        ...self::experienceFields('relevant_experience', 'Relevant experience', mustNotExceed: 'total_experience'),
                        self::salaryFields('current_salary', 'Current salary (per month)'),
                        self::salaryFields('expected_salary', 'Expected salary (per month)'),
                        Select::make('notice_period_days')
                            ->label('Notice period')
                            ->options(self::NOTICE_PERIODS)
                            ->required(),
                    ]),
                Section::make('Skills & resume')
                    ->icon('heroicon-o-document-text')
                    ->columns(['default' => 1, 'lg' => 2])
                    ->schema([
                        TagsInput::make('skills')
                            ->label('Skills')
                            ->placeholder('Type a skill and press Enter or comma')
                            ->splitKeys([','])
                            ->helperText('Add each key skill separately, e.g. Java, Spring Boot, SQL.')
                            ->required(),
                        FileUpload::make('resume_path')
                            ->label('Resume')
                            ->helperText('PDF, Word (DOC/DOCX) or a clear JPEG/PNG photo of the resume, up to 5 MB.')
                            ->disk('local')
                            ->visibility('private')
                            ->directory(fn (): string => TenantStorage::path('resumes'))
                            ->acceptedFileTypes(self::RESUME_TYPES)
                            ->maxSize(5120)
                            ->required(),
                    ]),
                Section::make('Source')
                    ->description('Where the candidate came from — this drives source analytics and referral bonuses.')
                    ->icon('heroicon-o-megaphone')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema([
                        Select::make('source_id')
                            ->label('Source')
                            ->relationship('source', 'name', ActiveMasterDataOptions::scope('source_id'))
                            ->required()
                            ->searchable()
                            ->preload(),
                        TextInput::make('source_details')
                            ->label('Source details')
                            ->placeholder('e.g. Naukri job ID, campaign name')
                            ->maxLength(255),
                        Select::make('referral_employee_id')
                            ->label('Referred by (employee)')
                            ->relationship('referralEmployee', 'first_name')
                            ->getOptionLabelFromRecordUsing(fn (Employee $record) => $record->fullName())
                            ->searchable()
                            ->preload(),
                        Textarea::make('remarks')
                            ->placeholder('Anything the next person should know')
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),
                Section::make('Possible duplicate candidate')
                    ->description('This candidate matches an existing record. Open the existing candidate and add an application there instead of creating a second record.')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->iconColor('warning')
                    ->columnSpanFull()
                    ->visible(fn ($livewire): bool => $livewire instanceof CreateCandidate && $livewire->duplicateMatches !== [])
                    ->schema([
                        TextEntry::make('duplicate_matches')
                            ->hiddenLabel()
                            ->state(fn ($livewire): array => collect($livewire->duplicateMatches)
                                ->map(fn (array $match): string => "{$match['name']} ({$match['candidate_code']}) · Mobile {$match['mobile']} · Email {$match['email']} · {$match['match']}, {$match['confidence']}% confidence")
                                ->all())
                            ->listWithLineBreaks()
                            ->bulleted(),
                        Textarea::make('duplicate_override_reason')
                            ->label('Justification for creating a new candidate anyway')
                            ->helperText('Recorded in the audit log.')
                            ->visible(fn (): bool => (bool) auth()->user()?->can('candidates.override-duplicate'))
                            ->maxLength(1000),
                    ]),
            ]);
    }

    /**
     * Years and months side by side; the stored decimal-years column is filled from them. Relevant
     * experience may not exceed total experience: checked when saving, and shown as soon as either
     * of the two is changed.
     *
     * @return array<int, FusedGroup|Hidden>
     */
    public static function experienceFields(string $attribute, string $label, ?string $mustNotExceed = null, ?string $mustCover = null): array
    {
        $smaller = $mustNotExceed !== null ? $attribute : $mustCover;
        $larger = $mustNotExceed ?? $attribute;

        $showIfExceeded = function (TextInput $component, Get $get, LivewireComponent $livewire) use ($attribute, $smaller, $larger): void {
            if ($smaller === null || blank($get("{$smaller}_years"))) {
                return;
            }

            $path = Str::beforeLast($component->getStatePath(), $attribute)."{$smaller}_years";

            $livewire->resetErrorBag($path);

            if (self::experienceExceeds($get, $smaller, $larger)) {
                $livewire->addError($path, self::RELEVANT_EXPERIENCE_MESSAGE);
            }
        };

        $part = fn (string $unit) => function (TextInput $component, ?Candidate $record) use ($attribute, $unit): void {
            if ($record !== null) {
                $component->state(ExperienceDuration::fromYears($record->getAttribute($attribute))[$unit] ?? null);
            }
        };

        $years = TextInput::make("{$attribute}_years")
            ->hiddenLabel()
            ->validationAttribute(strtolower($label).' (years)')
            ->integer()
            ->minValue(0)
            ->maxValue(60)
            ->required()
            ->suffix('years')
            ->dehydrated(false)
            ->live(onBlur: true)
            ->afterStateUpdated($showIfExceeded)
            ->afterStateHydrated($part('years'));

        if ($mustNotExceed !== null) {
            $years->rule(fn (Get $get): Closure => function (string $field, mixed $value, Closure $fail) use ($get, $attribute, $mustNotExceed): void {
                if (self::experienceExceeds($get, $attribute, $mustNotExceed)) {
                    $fail(self::RELEVANT_EXPERIENCE_MESSAGE);
                }
            });
        }

        return [
            FusedGroup::make([
                $years,
                TextInput::make("{$attribute}_months")
                    ->hiddenLabel()
                    ->validationAttribute(strtolower($label).' (months)')
                    ->integer()
                    ->minValue(0)
                    ->maxValue(11)
                    ->default(0)
                    ->required()
                    ->suffix('months')
                    ->dehydrated(false)
                    ->live(onBlur: true)
                    ->afterStateUpdated($showIfExceeded)
                    ->afterStateHydrated($part('months')),
            ])
                ->label($label)
                ->markAsRequired()
                ->columns(2),
            Hidden::make($attribute)
                ->dehydrateStateUsing(fn (Get $get): ?float => ExperienceDuration::toYears($get("{$attribute}_years"), $get("{$attribute}_months"))),
        ];
    }

    private static function experienceExceeds(Get $get, string $smaller, string $larger): bool
    {
        $own = ExperienceDuration::toYears($get("{$smaller}_years"), $get("{$smaller}_months"));
        $limit = ExperienceDuration::toYears($get("{$larger}_years"), $get("{$larger}_months"));

        return $own !== null && $limit !== null && $own > $limit;
    }

    public static function salaryFields(string $attribute, string $label): FusedGroup
    {
        return FusedGroup::make([
            TextInput::make($attribute)
                ->hiddenLabel()
                ->validationAttribute(strtolower($label))
                ->numeric()
                ->minValue(0)
                ->prefix('₹')
                ->placeholder('e.g. 45000')
                ->required(),
            Select::make("{$attribute}_basis")
                ->hiddenLabel()
                ->validationAttribute(strtolower($label).' basis')
                ->options(SalaryBasis::options())
                ->default(SalaryBasis::MonthlyCtc->value)
                ->selectablePlaceholder(false)
                ->required(),
        ])
            ->label($label)
            ->markAsRequired()
            ->belowContent(fn (?Candidate $record): ?string => $record?->getAttribute($attribute) !== null && $record->getAttribute("{$attribute}_basis") === null
                ? 'Saved before monthly figures were used, so it may be a yearly amount. Enter the amount per month.'
                : null)
            ->columns(2);
    }
}
