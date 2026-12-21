<?php

namespace App\Filament\Resources\Offers\Schemas;

use App\Enums\SalaryApprovalStatus;
use App\Filament\Resources\CandidateApplications\Schemas\ApplicationPicker;
use App\Filament\Resources\Offers\Actions\SalaryApprovalActions;
use App\Filament\Support\ActiveMasterDataOptions;
use App\Filament\Support\LetterDetailFields;
use App\Filament\Support\SalaryApprovalTrail;
use App\Models\CandidateApplication;
use App\Models\Offer;
use App\Models\SalaryApproval;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferService;
use App\Services\SalaryApprovals\SalaryApprovals;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Component;

class OfferForm
{
    /**
     * What the recruiter writes to the approvers with a new offer. It is no field of the offer.
     */
    public const string APPROVAL_NOTE = 'approval_note';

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

                        foreach (self::requisitionDefaults($application) as $field => $value) {
                            $set($field, $value);
                        }

                        HumiqPlacementFields::dropWhatNoLongerApplies($get, $set, $record);
                    }),
                self::salaryApproval(),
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
                        Select::make('location_id')
                            ->relationship('location', 'name', ActiveMasterDataOptions::scope('location_id'))
                            ->required()
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(HumiqPlacementFields::dropWhatNoLongerApplies(...)),
                    ]),
                Section::make('Compensation')
                    ->columns(['default' => 1, 'md' => 2])
                    ->disabled(self::salaryIsLocked(...))
                    ->description(OfferCompensationFields::definition(...))
                    ->schema(OfferCompensationFields::make()),
                Section::make('Salary breakup')
                    ->disabled(self::salaryIsLocked(...))
                    ->visible(OfferSalaryFields::visible(...))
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
                Section::make('Offer letter')
                    ->columns(['default' => 1, 'md' => 2])
                    ->disabled(fn (?Offer $record): bool => $record !== null && ! $record->termsAreEditable())
                    ->description(fn (Get $get, ?Offer $record, Component $livewire): ?string => LetterDetailFields::hasAny($get, $record, $livewire)
                        ? 'What is shown in grey goes into the letter by itself. Type only what is different for this person.'
                        : null)
                    ->schema([OfferLetterSelect::make()->columnSpanFull(), ...LetterDetailFields::forOffer()]),
                // Last, because it follows from everything above. It can still be changed after release: it is no offer term.
                Section::make('Salary in HumIQ')
                    ->columns(['default' => 1, 'md' => 2])
                    ->visible(HumiqPlacementFields::available(...))
                    ->description('Choose from HumIQ\'s own lists, so HumIQ works out the salary from the same details. Anything left open here can be settled when you hand the candidate over.')
                    ->schema(HumiqPlacementFields::make()),
                Textarea::make('remarks')
                    ->columnSpanFull(),
                // The offer's own remarks stay inside; this goes to the approvers with the salary.
                Section::make('Send for approval')
                    ->visible(fn (string $operation): bool => $operation === 'create' && app(SalaryApprovals::class)->areNeeded())
                    ->description('The approvers see the whole salary above and can change it. You send the offer to the candidate once the last level has approved it.')
                    ->schema([
                        SalaryApprovalTrail::make(fn () => null),
                        SalaryApprovalActions::note()->statePath(self::APPROVAL_NOTE),
                    ]),
            ]);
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
                    ? 'The salary is approved'.($approval($record)->isRevised() ? ', with changes by the approvers' : '').'. Use "Release Offer" to send it to the candidate with exactly this salary.'
                    : 'The offer went out with the approved salary.',
                SalaryApprovalStatus::SentBack => 'The salary was sent back. Change it below and save, then use "Send salary for approval" again.',
                default => 'The salary has to be approved before the offer can go to the candidate. Use "Send salary for approval".',
            })
            ->collapsed(fn (?Offer $record): bool => $record !== null && ! $record->termsAreEditable())
            ->schema([SalaryApprovalTrail::make($approval)]);
    }

    /**
     * After the release, and while the salary is with the approvers or approved.
     */
    private static function salaryIsLocked(?Offer $record): bool
    {
        return $record !== null && (! $record->termsAreEditable() || ($record->latestSalaryApproval()?->status->holdsTheSalary() ?? false));
    }

    /**
     * Designation/location the offer should default to, taken from the application's requisition.
     *
     * @return array{designation_id?: int, location_id?: int}
     */
    public static function requisitionDefaults(?CandidateApplication $application): array
    {
        return array_filter([
            'designation_id' => $application?->requisition?->designation_id,
            'location_id' => $application?->requisition?->location_id,
        ]);
    }
}
