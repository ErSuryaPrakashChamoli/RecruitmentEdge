<?php

namespace App\Filament\Resources\Offers\Schemas;

use App\Filament\Resources\CandidateApplications\Schemas\ApplicationPicker;
use App\Filament\Support\ActiveMasterDataOptions;
use App\Filament\Support\LetterDetailFields;
use App\Models\CandidateApplication;
use App\Models\Offer;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferService;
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
                Section::make('Position')
                    ->columns(['default' => 1, 'md' => 2])
                    ->disabled(fn (?Offer $record): bool => $record !== null && ! $record->termsAreEditable())
                    ->description(fn (?Offer $record): ?string => $record !== null && ! $record->termsAreEditable() ? 'Released terms are locked. Use "Request revision" to change them.' : null)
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
                    ->disabled(fn (?Offer $record): bool => $record !== null && ! $record->termsAreEditable())
                    ->description(OfferCompensationFields::definition(...))
                    ->schema(OfferCompensationFields::make()),
                Section::make('Salary breakup')
                    ->disabled(fn (?Offer $record): bool => $record !== null && ! $record->termsAreEditable())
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
            ]);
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
