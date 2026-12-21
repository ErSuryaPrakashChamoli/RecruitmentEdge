<?php

namespace App\Filament\Platform\Pages;

use App\Enums\BillingInterval;
use App\Enums\PlanStatus;
use App\Enums\PlanVersionStatus;
use App\Enums\PlatformCapability;
use App\Filament\Platform\Concerns\EditsEntitlements;
use App\Filament\Platform\Concerns\InteractsWithPlatform;
use App\Models\BillingPrice;
use App\Models\PlanVersion;
use App\Models\User;
use App\Services\Billing\Money;
use App\Services\Platform\PlatformDirectory;
use App\Services\Platform\TenantCommercialService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use UnitEnum;

/**
 * Platform commercial UI: the plan catalog as published — every plan version, what it grants by
 * entitlement, its prices (current and retired) and how many tenants are on it, then the plans
 * side by side (each at its latest published version, as assigned).
 *
 * Plan authoring (A1, through TenantCommercialService → PlanCatalogService): create a plan with
 * the modules and limits the operator chooses, publish its next version, edit its name,
 * description and availability, retire a version. A published version never changes, and nobody
 * moves to a new version until their plan is changed.
 *
 * Prices (Set price, through TenantCommercialService → PriceCatalogService, or billing:price): what
 * new subscriptions to an offered version pay. A new amount retires the current price; nothing edits
 * a price, and subscriptions keep the one they started on. Platform administrators only. Whether a
 * version can be priced is PriceCatalogService::ineligibility: the action is shown to every catalog
 * manager and disabled with that reason; the Prices column lists current prices by currency and
 * interval, or says why there are none — never a bare count.
 *
 * Delete plan (TenantCommercialService → PlanCatalogService::delete): only a plan nothing ever used
 * (PlanUsage); otherwise disabled with the reasons, and retirement remains the way out.
 */
class Plans extends Page implements HasTable
{
    use EditsEntitlements;
    use InteractsWithPlatform;
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Commercial';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Plan catalog';

    public static function canAccess(): bool
    {
        return self::allows(PlatformCapability::CommercialView);
    }

    /**
     * @return array{plans: list<string>, rows: list<array{entitlement: string, values: list<string>}>}
     */
    #[Computed]
    public function comparison(): array
    {
        return app(PlatformDirectory::class)->planComparison();
    }

    /**
     * The comparison is memoised for the request; a change made in this request redraws it.
     */
    private function forgetComparison(): void
    {
        unset($this->comparison);
    }

    private static function availabilityField(bool $withRetired): Radio
    {
        return Radio::make('status')->label('Availability')->required()->columnSpanFull()
            ->options([
                PlanStatus::Active->value => 'Offered',
                PlanStatus::Internal->value => 'Custom / internal',
                ...($withRetired ? [PlanStatus::Retired->value => 'Retired'] : []),
            ])
            ->descriptions([
                PlanStatus::Active->value => 'New tenants can be created on it, and any tenant moved to it.',
                PlanStatus::Internal->value => 'Assigned only deliberately by a platform administrator — for example one client\'s own package.',
                PlanStatus::Retired->value => 'No new assignments. Tenants on it keep it.',
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
            Section::make('Plan comparison')
                ->description('Every plan a tenant can be assigned, at its latest published version — the version a plan change assigns.')
                ->visible(fn (): bool => $this->comparison['plans'] !== [])
                ->schema([
                    RepeatableEntry::make('comparison_rows')->hiddenLabel()
                        ->state(fn (): array => array_map(fn (array $row): array => [
                            'entitlement' => $row['entitlement'],
                            ...collect($row['values'])->mapWithKeys(fn (string $value, int $index): array => ["plan_{$index}" => $value])->all(),
                        ], $this->comparison['rows']))
                        ->table(fn (): array => [
                            TableColumn::make('Entitlement'),
                            ...array_map(fn (string $plan): TableColumn => TableColumn::make($plan), $this->comparison['plans']),
                        ])
                        ->schema(fn (): array => [
                            TextEntry::make('entitlement')->weight('bold'),
                            ...array_map(fn (int $index): TextEntry => TextEntry::make("plan_{$index}")->badge()
                                ->color(fn (string $state): string => match (true) {
                                    $state === 'Not included' => 'gray',
                                    is_numeric($state) => 'info',
                                    default => 'success',
                                }), array_keys($this->comparison['plans'])),
                        ]),
                ]),
        ]);
    }

    /**
     * This request's answers per version and per plan (the table asks several times per row).
     *
     * @var array<string, mixed>
     */
    private array $catalogAnswers = [];

    private function pricingIneligibility(PlanVersion $record): ?string
    {
        $key = "price:{$record->getKey()}";

        return array_key_exists($key, $this->catalogAnswers) ? $this->catalogAnswers[$key] : $this->catalogAnswers[$key] = app(PlatformDirectory::class)->pricingIneligibility($record);
    }

    /**
     * @return list<string>
     */
    private function deletionBlockers(PlanVersion $record): array
    {
        return $this->catalogAnswers["delete:{$record->plan_id}"] ??= $record->plan === null ? ['the plan no longer exists'] : app(TenantCommercialService::class)->planDeletionBlockers($record->plan);
    }

    /**
     * The version's current prices ("INR 4,999.00 / Monthly"), or one line saying why there is none.
     *
     * @return list<string>
     */
    private function pricingSummary(PlanVersion $record): array
    {
        $why = $this->pricingIneligibility($record);
        $current = $record->currentPrices->sortBy(fn (BillingPrice $price): string => $price->currency.$price->interval->value)
            ->map(fn (BillingPrice $price): string => "{$price->money()->format()} / {$price->interval->label()}".($why === null ? '' : ' · not sold'))
            ->values()->all();
        $history = (int) $record->getAttribute('retired_prices') > 0 ? " · {$record->getAttribute('retired_prices')} retired" : '';

        return match (true) {
            $why === null && $current === [] => ["No price — set one{$history}"],
            $why === null => $current,
            $record->status !== PlanVersionStatus::Published => [...$current, "Version retired — no new prices{$history}"],
            $record->plan?->status === PlanStatus::Internal => [...$current, 'Priced per customer (agreement)'],
            default => [...$current, "Plan retired — no new prices{$history}"],
        };
    }

    public function table(Table $table): Table
    {
        $directory = app(PlatformDirectory::class);

        return $table
            ->query(fn (): Builder => $directory->planCatalog())
            ->defaultSort('plan_id', 'desc')
            ->columns([
                TextColumn::make('plan.name')->label('Plan')->description(fn (PlanVersion $record): string => (string) $record->plan?->code),
                TextColumn::make('plan.status')->label('Offered')->badge()
                    ->formatStateUsing(fn (PlanStatus $state): string => match ($state) {
                        PlanStatus::Active => 'To new tenants',
                        PlanStatus::Internal => 'Internal only',
                        PlanStatus::Retired => 'Retired',
                    })
                    ->color(fn (PlanStatus $state): string => match ($state) {
                        PlanStatus::Active => 'success',
                        PlanStatus::Internal => 'gray',
                        PlanStatus::Retired => 'danger',
                    }),
                TextColumn::make('version')->formatStateUsing(fn (int $state): string => "v{$state}"),
                TextColumn::make('status')->label('Version status')->badge()
                    ->formatStateUsing(fn (PlanVersionStatus $state): string => ucfirst($state->value))
                    ->color(fn (PlanVersionStatus $state): string => $state === PlanVersionStatus::Published ? 'success' : 'gray'),
                // What new subscriptions to this version pay, by currency and interval — or why
                // nothing (never a misleading zero).
                TextColumn::make('pricing')->label('Prices (new subscriptions)')->badge()->wrap()
                    ->state(fn (PlanVersion $record): array => $this->pricingSummary($record))
                    ->color(fn (string $state): string => match (true) {
                        str_starts_with($state, 'No price') => 'warning',
                        str_ends_with($state, 'not sold') || ! str_contains($state, ' / ') => 'gray',
                        default => 'success',
                    }),
                TextColumn::make('published_at')->label('Published')->date()->placeholder('—')->visibleFrom('lg'),
                TextColumn::make('tenants_count')->label('Tenants on it')->numeric()->visibleFrom('md'),
            ])
            ->filters([
                SelectFilter::make('plan_status')->label('Offered')
                    ->options([PlanStatus::Active->value => 'To new tenants', PlanStatus::Internal->value => 'Internal only', PlanStatus::Retired->value => 'Retired'])
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->whereHas('plan', fn (Builder $plan) => $plan->where('status', $data['value'])) : $query),
            ])
            ->headerActions([
                Action::make('createPlan')
                    ->label('Create plan')
                    ->visible(fn (): bool => $this->permits(PlatformCapability::CommercialManage))
                    ->icon('heroicon-o-plus')
                    ->modalHeading('Create a plan')
                    ->modalDescription('WHAT: a new plan, published as v1 with the modules and limits you choose. WHEN: now; no tenant is on it until one is assigned. REVERSIBLE: a published version never changes — publish a new version, or retire it.')
                    ->modalWidth(Width::FourExtraLarge)
                    ->fillForm(fn (): array => ['status' => PlanStatus::Active->value, ...self::entitlementFormState([])])
                    ->schema([
                        Section::make('Plan')->columns(2)->schema([
                            TextInput::make('name')->required()->maxLength(255)->live(onBlur: true)
                                ->afterStateUpdated(fn (Get $get, Set $set, ?string $state) => blank($get('code')) ? $set('code', Str::slug((string) $state)) : null),
                            TextInput::make('code')->required()->maxLength(64)->regex('/^[a-z0-9]+(-[a-z0-9]+)*$/')
                                ->helperText('Lowercase letters, digits and hyphens. It names the plan for good (tenants:plan) and cannot be changed.'),
                            Textarea::make('description')->maxLength(255)->columnSpanFull(),
                            self::availabilityField(withRetired: false),
                        ]),
                        ...self::entitlementFields(),
                        Textarea::make('notes')->label('Version notes (optional)')->maxLength(255),
                    ])
                    ->modalSubmitActionLabel('Publish v1')
                    ->action(fn (array $data) => self::perform(
                        fn (User $operator): PlanVersion => app(TenantCommercialService::class)->createPlan((string) $data['code'], (string) $data['name'], $data['description'] ?? null, PlanStatus::from((string) $data['status']), self::entitlementValues($data), $data['notes'] ?? null, $operator),
                        fn (PlanVersion $version): Notification => Notification::make()->title("{$version->label()} published")->success(),
                    ))
                    ->after(fn () => $this->forgetComparison()),
            ])
            ->recordActions([
                Action::make('view')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->modalHeading(fn (PlanVersion $record): string => $record->label())
                    ->modalDescription(fn (PlanVersion $record): ?string => $record->plan?->description)
                    ->modalSubmitAction(false)
                    ->schema([
                        KeyValueEntry::make('grants')->label('What this version grants')->keyLabel('Entitlement')->valueLabel('Value')
                            ->state(fn (PlanVersion $record): array => $directory->grants($record)),
                        RepeatableEntry::make('prices')->label('Prices')
                            ->state(fn (PlanVersion $record): array => $directory->prices((int) $record->getKey())->map(fn (BillingPrice $price): array => [
                                'amount' => $price->money()->format(),
                                'interval' => $price->interval->label(),
                                'state' => $price->is_current ? 'Current' : 'Retired',
                                'from' => $price->effective_from?->toFormattedDateString(),
                                'until' => $price->effective_until?->toFormattedDateString(),
                            ])->all())
                            ->placeholder('No price published')
                            ->table([TableColumn::make('Amount'), TableColumn::make('Interval'), TableColumn::make('State'), TableColumn::make('From'), TableColumn::make('Until')])
                            ->schema([
                                TextEntry::make('amount'),
                                TextEntry::make('interval'),
                                TextEntry::make('state')->badge()->color(fn (string $state): string => $state === 'Current' ? 'success' : 'gray'),
                                TextEntry::make('from')->placeholder('—'),
                                TextEntry::make('until')->placeholder('—'),
                            ]),
                    ]),
                ActionGroup::make([
                    Action::make('setPrice')
                        ->label('Set price')
                        ->icon('heroicon-o-banknotes')
                        // Offered to every catalog manager on every version; the pricing service's own
                        // rule disables it, and says why (internal, retired) — never silently hidden.
                        ->visible(fn (): bool => $this->permits(PlatformCapability::CommercialManage))
                        ->disabled(fn (PlanVersion $record): bool => $this->pricingIneligibility($record) !== null)
                        ->tooltip(fn (PlanVersion $record): ?string => $this->pricingIneligibility($record))
                        ->modalHeading(fn (PlanVersion $record): string => "Set the price of {$record->label()}")
                        ->modalDescription('WHAT: what new subscriptions to this version pay, in one currency and interval. EXISTING SUBSCRIPTIONS: keep the price they started on; issued invoices never change. REVERSIBLE: set another amount — the current price is retired and kept in its history, never edited.')
                        ->fillForm(['currency' => Money::currencies()[0] ?? null, 'interval' => BillingInterval::Month->value])
                        ->schema([
                            Select::make('currency')->required()->live()
                                ->options(fn (): array => array_combine(Money::currencies(), Money::currencies())),
                            Select::make('interval')->required()->live()
                                ->options(collect(BillingInterval::cases())->mapWithKeys(fn (BillingInterval $interval): array => [$interval->value => $interval->label()])->all()),
                            TextInput::make('amount')->label('Amount per period')->required()->regex('/^\d+(\.\d+)?$/')
                                ->helperText(function (Get $get, PlanVersion $record) use ($directory): string {
                                    $current = $directory->prices((int) $record->getKey())
                                        ->first(fn (BillingPrice $price): bool => $price->is_current && $price->currency === $get('currency') && $price->interval->value === $get('interval'));

                                    return ($current === null ? 'No current price in this currency and interval.' : "Current price: {$current->money()->format()}.").' In the currency\'s own decimals.';
                                }),
                        ])
                        ->modalSubmitActionLabel('Publish price')
                        ->action(fn (array $data, PlanVersion $record) => self::perform(
                            fn (User $operator): BillingPrice => app(TenantCommercialService::class)->publishPrice($record, (string) $data['amount'], (string) $data['currency'], (string) $data['interval'], $operator),
                            fn (BillingPrice $price): Notification => Notification::make()->title("{$record->label()}: {$price->money()->format()} / {$price->interval->label()}")->body('New subscriptions start at this price; existing ones keep theirs.')->success(),
                        )),
                    Action::make('publishVersion')
                        ->label('Publish new version')
                        ->icon('heroicon-o-document-plus')
                        ->visible(fn (PlanVersion $record): bool => $this->permits(PlatformCapability::CommercialManage) && $record->plan?->status !== PlanStatus::Retired)
                        ->modalHeading(fn (PlanVersion $record): string => "Publish the next version of {$record->plan?->name}")
                        ->modalDescription(fn (PlanVersion $record): string => "Starts from v{$record->version}. WHAT: a new version with the modules and limits you choose; every published version stays as it is. WHO MOVES: nobody — tenants stay on their version until their plan is changed (Change plan assigns the latest version). REVERSIBLE: retire the new version; it never changes once published.")
                        ->modalWidth(Width::FourExtraLarge)
                        ->fillForm(fn (PlanVersion $record): array => self::entitlementFormState($directory->versionValues($record)))
                        ->schema([
                            ...self::entitlementFields(),
                            Textarea::make('notes')->label('Version notes (optional)')->maxLength(255),
                        ])
                        ->modalSubmitActionLabel('Publish')
                        ->action(fn (array $data, PlanVersion $record) => self::perform(
                            fn (User $operator): PlanVersion => app(TenantCommercialService::class)->publishPlanVersion((string) $record->plan?->code, self::entitlementValues($data), $data['notes'] ?? null, $operator),
                            fn (PlanVersion $version): Notification => Notification::make()->title("{$version->label()} published")->body('Tenants on earlier versions stay there until their plan is changed.')->success(),
                        ))
                        ->after(fn () => $this->forgetComparison()),
                    Action::make('editPlan')
                        ->label('Edit plan')
                        ->visible(fn (): bool => $this->permits(PlatformCapability::CommercialManage))
                        ->icon('heroicon-o-pencil-square')
                        ->modalHeading(fn (PlanVersion $record): string => "Edit {$record->plan?->name}")
                        ->modalDescription('WHAT: the plan\'s name, description and availability — never what a published version grants. Retiring stops new assignments; tenants on the plan keep it. WHEN: immediately. REVERSIBLE: yes.')
                        ->fillForm(fn (PlanVersion $record): array => ['name' => $record->plan?->name, 'description' => $record->plan?->description, 'status' => $record->plan?->status->value])
                        ->schema([
                            TextInput::make('name')->required()->maxLength(255),
                            Textarea::make('description')->maxLength(255),
                            self::availabilityField(withRetired: true),
                        ])
                        ->action(fn (array $data, PlanVersion $record) => self::perform(fn (User $operator) => app(TenantCommercialService::class)->updatePlan((string) $record->plan?->code, (string) $data['name'], $data['description'] ?? null, PlanStatus::from((string) $data['status']), $operator), 'Plan saved'))
                        ->after(fn () => $this->forgetComparison()),
                    Action::make('deletePlan')
                        ->label('Delete plan')
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->visible(fn (): bool => $this->permits(PlatformCapability::CommercialManage))
                        ->disabled(fn (PlanVersion $record): bool => $this->deletionBlockers($record) !== [])
                        ->tooltip(fn (PlanVersion $record): ?string => $this->deletionBlockers($record) === [] ? null : 'Cannot be deleted: '.implode('; ', $this->deletionBlockers($record)).'. Retire it instead.')
                        ->requiresConfirmation()
                        ->modalHeading(fn (PlanVersion $record): string => "Delete {$record->plan?->name} ({$record->plan?->code})")
                        ->modalDescription('PERMANENT: the plan, every version of it and what they grant are removed. Possible only because no tenant, price, subscription, invoice or agreement has ever used it; the platform audit keeps a record of what was deleted. Anything ever used is retired instead.')
                        ->schema(fn (PlanVersion $record): array => [
                            TextInput::make('confirmation')->label("Type the plan's code ({$record->plan?->code}) to confirm")->required(),
                            Textarea::make('reason')->required()->maxLength(255),
                        ])
                        ->modalSubmitActionLabel('Delete permanently')
                        ->action(fn (array $data, PlanVersion $record) => self::perform(fn (User $operator) => app(TenantCommercialService::class)->deletePlan((string) $record->plan?->code, (string) $data['confirmation'], (string) $data['reason'], $operator), 'Plan deleted'))
                        ->after(fn () => $this->forgetComparison()),
                    Action::make('retireVersion')
                        ->label('Retire version')
                        ->icon('heroicon-o-archive-box-x-mark')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->visible(fn (PlanVersion $record): bool => $this->permits(PlatformCapability::CommercialManage) && $record->status === PlanVersionStatus::Published)
                        ->modalHeading(fn (PlanVersion $record): string => "Retire {$record->label()}")
                        ->modalDescription(fn (PlanVersion $record): string => "WHAT: {$record->label()} can no longer be assigned. TENANTS ON IT: {$record->tenants_count} — they keep it, and what it grants, until their plan is changed. REVERSIBLE: no — publish a new version instead.")
                        ->modalSubmitActionLabel('Retire')
                        ->action(fn (PlanVersion $record) => self::perform(fn (User $operator) => app(TenantCommercialService::class)->retirePlanVersion((int) $record->getKey(), $operator), 'Version retired'))
                        ->after(fn () => $this->forgetComparison()),
                ]),
            ])
            ->recordUrl(null)
            ->paginated([25, 50])
            ->emptyStateHeading('No plans published');
    }
}
