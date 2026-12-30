<?php

namespace App\Filament\Resources\Offers\Schemas;

use App\Enums\EmployeeStatus;
use App\Enums\EmploymentType;
use App\Enums\OfferLetterType;
use App\Enums\OfferStatus;
use App\Enums\SalaryApprovalStatus;
use App\Filament\Resources\CandidateApplications\Schemas\ApplicationPicker;
use App\Filament\Resources\Offers\Actions\SalaryApprovalActions;
use App\Filament\Support\ActiveMasterDataOptions;
use App\Filament\Support\LetterDetailFields;
use App\Filament\Support\NameInput;
use App\Filament\Support\SalaryApprovalTrail;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\ConsultantCategory;
use App\Models\Employee;
use App\Models\Offer;
use App\Models\OfferAcceptance;
use App\Models\OfferLetterTemplate;
use App\Models\SalaryApproval;
use App\Models\Shift;
use App\Rules\MobileNumber;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferResponseService;
use App\Services\OfferService;
use App\Services\PhoneNumber;
use App\Services\SalaryApprovals\SalaryApprovals;
use Closure;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Component;

class OfferForm
{
    /**
     * What the recruiter writes to the approvers with a new offer. It is no field of the offer.
     */
    public const string APPROVAL_NOTE = 'approval_note';

    /**
     * The candidate's details on the form, by the candidate's own column. They are no fields of the offer: what is put
     * right is saved to the candidate (OfferService::correctCandidate()).
     *
     * @var array<string, string>
     */
    public const array CANDIDATE = ['candidate_full_name' => 'full_name', 'candidate_mobile' => 'mobile', 'candidate_email' => 'email'];

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                TextInput::make('offer_code')
                    ->disabled()
                    ->dehydrated(false)
                    ->hidden(fn (string $operation): bool => $operation === 'create'),
                ApplicationPicker::make(modifyOptionsQueryUsing: fn (Builder $query): Builder => OfferService::eligibleApplications($query))
                    ->required()
                    ->disabled(fn (string $operation): bool => $operation !== 'create')
                    ->helperText(fn (string $operation): string => $operation === 'create'
                        ? 'Only Selected applications without another open offer are listed.'
                        : 'An offer stays with its application.')
                    ->live()
                    ->afterStateUpdated(function (mixed $state, Get $get, Set $set, ?Offer $record): void {
                        $application = filled($state) ? ApplicationPicker::selectableApplications()->with('requisition')->find($state) : null;

                        foreach ([...self::requisitionDefaults($application), ...self::candidateDefaults($application)] as $field => $value) {
                            $set($field, $value);
                        }

                        if (blank($get('humiq_company_code'))) {
                            self::takeTheLettersCompany($get, $set, $record);
                        }

                        HumiqPlacementFields::dropWhatNoLongerApplies($get, $set, $record);
                    }),
                self::acceptance(),
                self::candidate(),
                self::salaryApproval(),
                self::letter(),
                Section::make('Position')
                    ->columns(['default' => 1, 'md' => 2])
                    ->disabled(self::salaryIsLocked(...))
                    ->description(fn (?Offer $record): ?string => match (true) {
                        $record !== null && ! $record->termsAreEditable() => 'Released terms are locked. Use "Request revision" to change them.',
                        self::salaryIsLocked($record) => 'Part of the salary the approvers decide on, so it cannot change now.',
                        default => null,
                    })
                    ->schema([
                        Select::make('designation_id')
                            ->relationship('designation', 'name', ActiveMasterDataOptions::scope('designation_id'))
                            ->required()
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(HumiqPlacementFields::dropWhatNoLongerApplies(...)),
                        Select::make('department_id')
                            ->relationship('department', 'name', ActiveMasterDataOptions::scope('department_id'))
                            ->helperText('Taken from the requisition. Change it only for this person.')
                            ->required()
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(HumiqPlacementFields::dropWhatNoLongerApplies(...)),
                        Select::make('location_id')
                            ->relationship('location', 'name', ActiveMasterDataOptions::scope('location_id'))
                            ->required()
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(HumiqPlacementFields::dropWhatNoLongerApplies(...)),
                        // A consultant is engaged as one: OfferService keeps the type with the letter.
                        Select::make('employment_type')
                            ->label('Employment type')
                            ->options(self::employmentTypes())
                            ->hidden(fn (Get $get): bool => self::isConsultant($get))
                            ->required()
                            ->live()
                            ->afterStateUpdated(HumiqPlacementFields::dropWhatNoLongerApplies(...)),
                    ]),
                self::handOver(),
                // A consultant is paid by a salary structure too, the one made for consultants (owner, 2026-12-24).
                Section::make('Compensation')
                    ->columns(['default' => 1, 'md' => 2])
                    ->disabled(self::salaryIsLocked(...))
                    ->description(OfferCompensationFields::definition(...))
                    ->schema(OfferCompensationFields::make()),
                Section::make('Salary breakup')
                    ->disabled(self::salaryIsLocked(...))
                    ->visible(fn (?Offer $record): bool => OfferSalaryFields::visible($record))
                    ->description(OfferSalaryFields::description(...))
                    ->schema(OfferSalaryFields::make()),
                Section::make('Timeline')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->disabled(fn (?Offer $record): bool => $record !== null && ! $record->termsAreEditable())
                    ->schema([
                        DatePicker::make('offer_date')
                            ->default(fn (): string => MetricPeriod::now()->toDateString())
                            ->required(),
                        DatePicker::make('offer_expiry')
                            ->label('Offer valid until')
                            ->required()
                            ->afterOrEqual('offer_date'),
                        DatePicker::make('expected_joining_date')
                            ->required()
                            ->afterOrEqual('offer_date')
                            ->live()
                            ->afterStateUpdated(HumiqPlacementFields::dropWhatNoLongerApplies(...)),
                    ]),
                Section::make('Letter details')
                    ->columns(['default' => 1, 'md' => 2])
                    ->disabled(fn (?Offer $record): bool => $record !== null && ! $record->termsAreEditable())
                    ->visible(fn (Get $get, ?Offer $record, Component $livewire): bool => LetterDetailFields::hasAny($get, $record, $livewire))
                    ->description('What is shown in grey goes into the letter by itself. Type only what is different for this person.')
                    ->schema(LetterDetailFields::forOffer()),
                // Last, because it follows from everything above. It can still be changed after release: it is no offer term.
                Section::make('Salary in HumIQ')
                    ->columns(['default' => 1, 'md' => 2])
                    ->visible(HumiqPlacementFields::available(...))
                    ->description('Choose from HumIQ\'s own lists, so HumIQ works out the salary from the same details. HumIQ\'s salary structure is the one linked to the salary structure above; anything left open here is settled when you hand the person over.')
                    ->schema(HumiqPlacementFields::make(withCompany: false, withStructure: false)),
                Textarea::make('remarks')
                    ->columnSpanFull(),
                Checkbox::make('details_checked')
                    ->label('I have checked the candidate\'s details, the position, the salary and the letter above')
                    ->helperText('Against the candidate\'s resume, information form and papers, so the letter says the right things.')
                    ->accepted()
                    ->validationMessages(['accepted' => 'Check the details above, then tick this.'])
                    ->dehydrated(false)
                    ->visible(fn (string $operation): bool => $operation === 'create')
                    ->columnSpanFull(),
                // The offer's own remarks stay inside; this goes to the approvers with the salary.
                Section::make('Send for approval')
                    ->visible(fn (string $operation): bool => $operation === 'create' && app(SalaryApprovals::class)->areNeeded())
                    ->description('The approvers see the whole salary above and can change it, with what the candidate brings, earns and expects, their interview feedback and the papers below. You send the offer to the candidate once the last level has approved it.')
                    ->schema([
                        SalaryApprovalTrail::make(fn () => null),
                        SalaryProofFields::make(),
                        SalaryApprovalActions::note()->statePath(self::APPROVAL_NOTE),
                    ]),
            ]);
    }

    /**
     * The candidate as RMS has them, to be checked before the offer is made. Whoever may change the candidate puts a
     * mistake right here; it is saved to the candidate with the offer.
     */
    private static function candidate(): Section
    {
        $candidate = fn (Get $get, ?Model $record): ?Candidate => OfferCompensationFields::application($get, $record)?->candidate;
        $isLocked = fn (Get $get, ?Model $record): bool => ($record instanceof Offer && ! $record->termsAreEditable())
            || ! ($candidate($get, $record) !== null && (bool) auth()->user()?->can('update', $candidate($get, $record)));

        return Section::make('Candidate')
            ->columns(['default' => 1, 'md' => 3])
            ->visible(fn (Get $get, ?Model $record): bool => $candidate($get, $record) !== null)
            ->description(fn (Get $get, ?Model $record): string => $isLocked($get, $record) && ! ($record instanceof Offer && ! $record->termsAreEditable())
                ? 'Check these against the candidate\'s papers. Only whoever recruits the candidate can change them.'
                : 'Check these against the candidate\'s papers: the letter is written with them.'.($record instanceof Offer && $record->isLockedByApproval() ? '' : ' What you put right here is saved to the candidate too.'))
            ->schema([
                NameInput::make('candidate_full_name')
                    ->label('Full name')
                    ->required()
                    ->disabled($isLocked),
                TextInput::make('candidate_mobile')
                    ->label('Mobile')
                    ->tel()
                    ->maxLength(20)
                    ->required()
                    ->disabled($isLocked)
                    ->rule(fn (Get $get, ?Model $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($candidate, $get, $record): void {
                        // A number from before the check stands in the way of nothing; only a new one is checked.
                        if ($value !== $candidate($get, $record)?->mobile) {
                            (new MobileNumber)->validate($attribute, $value, $fail);
                        }
                    })
                    ->dehydrateStateUsing(fn (?string $state): ?string => PhoneNumber::isMobile($state) ? PhoneNumber::stored($state) : $state),
                TextInput::make('candidate_email')
                    ->label('Email')
                    ->email()
                    ->maxLength(255)
                    ->required()
                    ->disabled($isLocked)
                    ->helperText('The offer link goes to this address.'),
            ]);
    }

    /**
     * What kind of letter the person gets, which one, from which company, and the category with its target (every offer
     * has one since 2026-12-24, owner): chosen first, because the rest of the form follows from it (owner, 2026-12-23).
     */
    private static function letter(): Section
    {
        $termsLocked = fn (?Offer $record): bool => $record !== null && ! $record->termsAreEditable();

        return Section::make('Offer letter')
            ->columns(['default' => 1, 'md' => 2])
            ->schema([
                Radio::make('letter_type')
                    ->label('Type of letter')
                    ->options(OfferLetterType::options())
                    ->descriptions(OfferLetterType::descriptions())
                    ->default(OfferLetterType::Employment->value)
                    ->required()
                    ->columnSpanFull()
                    // The type decides the employment type, and so the salary structure: not changed under a salary with the approvers or approved.
                    ->disabled(fn (?Offer $record): bool => $termsLocked($record) || self::salaryIsLocked($record))
                    ->helperText(fn (?Offer $record): ?string => ! $termsLocked($record) && self::salaryIsLocked($record) ? 'The salary is with the approvers or approved, so the type stays as it is.' : null)
                    ->live()
                    ->afterStateUpdated(function (Get $get, Set $set, ?Offer $record): void {
                        $type = OfferLetterType::of($get('letter_type'));

                        if (filled($get('offer_letter_template_id')) && ! array_key_exists((int) $get('offer_letter_template_id'), OfferLetterTemplate::options($type))) {
                            $set('offer_letter_template_id', null);
                        }

                        self::takeTheLettersCompany($get, $set, $record);
                        HumiqPlacementFields::dropWhatNoLongerApplies($get, $set, $record);
                    }),
                OfferLetterSelect::make()
                    ->columnSpanFull()
                    ->disabled(fn (?Offer $record): bool => $termsLocked($record) || ($record !== null && filled($record->offer_letter_body)))
                    ->afterStateUpdated(function (Get $get, Set $set, ?Offer $record): void {
                        self::takeTheLettersCompany($get, $set, $record);
                        HumiqPlacementFields::dropWhatNoLongerApplies($get, $set, $record);
                    }),
                // The letter carries the company's legal name: after the release it stays the one the letter went out with.
                HumiqPlacementFields::company()
                    ->disabled($termsLocked),
                Select::make('consultant_category_id')
                    ->label('Category')
                    ->options(fn (?Offer $record): array => ConsultantCategory::options($record?->consultant_category_id))
                    // Every offer names one (owner, 2026-12-24), once there is one to choose.
                    ->required(fn (?Offer $record): bool => ConsultantCategory::options($record?->consultant_category_id) !== [])
                    ->disabled($termsLocked)
                    ->searchable()
                    ->live()
                    ->helperText(fn (Get $get): string => match (true) {
                        ($category = filled($get('consultant_category_id')) ? ConsultantCategory::query()->find($get('consultant_category_id')) : null) !== null => 'Target '.$category->targetInWords().'.',
                        ConsultantCategory::options() === [] => 'There is no category yet. Someone who manages the offer letters adds them under Categories.',
                        default => 'Its target goes into the letter.',
                    }),
            ]);
    }

    /**
     * @return array<string, string>
     */
    private static function employmentTypes(): array
    {
        return EmploymentType::ofEmployees();
    }

    /**
     * Whom the person reports to and what else HumIQ keeps of them, none of it in the letter: chosen before the offer is
     * made, carried to the joining when it is accepted and changed there after that (owner, 2026-12-23).
     */
    private static function handOver(): Section
    {
        $onTheJoining = fn (?Offer $record): bool => $record?->joining()->exists() ?? false;

        return Section::make('For HumIQ at hand-over')
            ->columns(['default' => 1, 'md' => 2])
            ->description(fn (?Offer $record): string => $onTheJoining($record)
                ? 'The offer was accepted: these are changed on the candidate\'s joining now.'
                : 'Not part of the letter. HumIQ gets these when the candidate is handed over.')
            ->disabled($onTheJoining)
            ->schema([
                Select::make('reporting_manager_id')
                    ->label('Reporting manager')
                    ->options(fn (?Offer $record): array => Employee::query()
                        ->where(fn ($query) => $query->where('status', EmployeeStatus::Active->value)->when($record?->reporting_manager_id, fn ($query, int $current) => $query->orWhereKey($current)))
                        ->orderBy('first_name')
                        ->get()
                        ->mapWithKeys(fn (Employee $employee): array => [$employee->id => $employee->fullName().' ('.$employee->employee_code.')'])
                        ->all())
                    // An offer made before this was asked starts from the requisition's manager.
                    ->formatStateUsing(fn (mixed $state, ?Offer $record): mixed => $state ?? $record?->candidateApplication?->requisition?->reporting_manager_id ?? $record?->candidateApplication?->requisition?->hiring_manager_id)
                    ->required(fn (?Offer $record): bool => ! $onTheJoining($record))
                    ->searchable(),
                Select::make('shift_id')
                    ->label('Shift')
                    ->options(fn (?Offer $record): array => Shift::query()
                        ->where(fn ($query) => $query->where('is_active', true)->when($record?->shift_id, fn ($query, int $current) => $query->orWhereKey($current)))
                        ->orderBy('name')
                        ->get()
                        ->mapWithKeys(fn (Shift $shift): array => [$shift->id => $shift->optionLabel()])
                        ->all())
                    ->formatStateUsing(fn (mixed $state, ?Offer $record): mixed => $state ?? $record?->candidateApplication?->requisition?->shift_id)
                    ->visible(fn (): bool => Shift::query()->where('is_active', true)->exists())
                    ->required(fn (?Offer $record): bool => ! $onTheJoining($record) && in_array('shift', app(HumiqHandovers::class)->required(), true))
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(HumiqPlacementFields::dropWhatNoLongerApplies(...)),
                ...HumiqPlacementFields::onOffer(),
            ]);
    }

    /**
     * The company the letter usually comes from, once the letter or its type changes.
     */
    private static function takeTheLettersCompany(Get $get, Set $set, ?Offer $record): void
    {
        $company = OfferLetterSelect::chosen($get, $record)?->humiq_company_code;

        if (filled($company) && app(HumiqCatalogues::class)->lists()?->entry('company', $company) !== null) {
            $set('humiq_company_code', $company);
        }
    }

    private static function isConsultant(Get $get): bool
    {
        return OfferLetterType::of($get('letter_type')) === OfferLetterType::Consultant;
    }

    /**
     * Where the salary of this offer stands with its approvers.
     */
    private static function salaryApproval(): Section
    {
        $approval = fn (?Offer $record): ?SalaryApproval => $record?->latestSalaryApproval();

        return Section::make('Salary approval')
            ->visible(fn (?Offer $record): bool => $approval($record) !== null || ($record !== null && SalaryApprovalActions::canBeSent($record)))
            ->description(fn (?Offer $record): string => match ($approval($record)?->status) {
                SalaryApprovalStatus::Pending => 'The salary is '.SalaryApprovals::whereItWaits($approval($record)).'. Until it is approved, only the approvers can change it.',
                SalaryApprovalStatus::Approved => $record->termsAreEditable()
                    ? 'The salary is approved'.($approval($record)->isRevised() ? ', with changes by the approvers' : '').'. Use "Release Offer" to send it to the candidate. Nothing on this offer can change now; if something has to, use "Change approved salary", and it needs approval again.'
                    : 'The offer went out with the approved salary.',
                SalaryApprovalStatus::SentBack => 'The salary was sent back. Change it below and save, then use "Send salary for approval" again.',
                default => 'The salary has to be approved before the offer can go to the candidate. Use "Send salary for approval".',
            })
            ->collapsed(fn (?Offer $record): bool => $record !== null && ! $record->termsAreEditable())
            ->schema([SalaryApprovalTrail::make($approval)]);
    }

    /**
     * How the candidate accepted: on the offer page, by ticking the consent and signing (owner, 2026-12-23).
     */
    private static function acceptance(): Section
    {
        $acceptance = fn (?Offer $record): ?OfferAcceptance => $record?->status === OfferStatus::Accepted
            ? app(OfferResponseService::class)->acceptanceOf($record)
            : null;

        return Section::make('Accepted by the candidate')
            ->visible(fn (?Offer $record): bool => $acceptance($record) !== null)
            ->columns(['default' => 1, 'md' => 2])
            ->schema([
                TextEntry::make('acceptance_signed')
                    ->label('Signed')
                    ->state(fn (?Offer $record): ?string => ($signed = $acceptance($record)) === null ? null
                        : 'Online, on '.$signed->signOff()->date().', '.match ($signed->proved_by) {
                            OfferResponseService::BY_EMAILED_CODE => 'through a copied link, with the code emailed to them',
                            OfferResponseService::BY_CODE_ON_PAGE => 'through a copied link, with a code shown on the page because email was not set up (not proof of who signed)',
                            default => 'through the link emailed to them',
                        }),
                TextEntry::make('acceptance_letter')
                    ->label('Signed copy of the letter')
                    ->state(fn (?Offer $record): ?string => match ($acceptance($record)?->signed_letter_status) {
                        OfferAcceptance::READY => 'Ready. Use "Download signed letter".',
                        OfferAcceptance::PENDING => 'Being made. It is ready in a few minutes; if not, use "Make Signed Letter".',
                        OfferAcceptance::FAILED => 'Could not be made. The acceptance and the signature are kept: use "Make Signed Letter".',
                        OfferAcceptance::UNAVAILABLE => 'None: the letter was sent before letters could be signed online.',
                        default => null,
                    }),
                TextEntry::make('acceptance_consent')
                    ->label('What they agreed to')
                    ->state(fn (?Offer $record): ?string => $acceptance($record)?->consent)
                    ->columnSpanFull(),
            ]);
    }

    /**
     * After the release, and while the salary is with the approvers or approved.
     */
    private static function salaryIsLocked(?Offer $record): bool
    {
        return $record !== null && (! $record->termsAreEditable() || ($record->latestSalaryApproval()?->status->holdsTheSalary() ?? false));
    }

    /**
     * Designation, department, location, employment type, reporting manager and shift the offer should default to, taken
     * from the application's requisition; a requisition for a consultant starts a consultant engagement letter.
     *
     * @return array{designation_id?: int, department_id?: int, location_id?: int, employment_type?: string, letter_type?: string, reporting_manager_id?: int, shift_id?: int}
     */
    public static function requisitionDefaults(?CandidateApplication $application): array
    {
        $requisition = $application?->requisition;
        $type = $requisition?->employment_type;

        return array_filter([
            'designation_id' => $requisition?->designation_id,
            'department_id' => $requisition?->department_id,
            'location_id' => $requisition?->location_id,
            ...($type === EmploymentType::Consultant
                ? ['letter_type' => OfferLetterType::Consultant->value]
                : ['employment_type' => $type?->value]),
            'reporting_manager_id' => $requisition?->reporting_manager_id ?? $requisition?->hiring_manager_id,
            'shift_id' => $requisition?->shift_id,
        ]);
    }

    /**
     * The candidate's details as the form has them, by the candidate's own column. A detail that could not be changed is
     * not among them.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function candidateDetailsIn(array $data): array
    {
        return collect(self::CANDIDATE)->filter(fn (string $column, string $field): bool => array_key_exists($field, $data))->mapWithKeys(fn (string $column, string $field): array => [$column => $data[$field]])->all();
    }

    /**
     * The candidate's details as RMS has them, for the form.
     *
     * @return array<string, string|null> self::CANDIDATE
     */
    public static function candidateDefaults(?CandidateApplication $application): array
    {
        return array_map(fn (string $column): ?string => $application?->candidate?->getAttribute($column), self::CANDIDATE);
    }
}
