<?php

namespace App\Filament\Platform\Pages;

use App\Enums\AgreementRenewal;
use App\Enums\AgreementStatus;
use App\Enums\BillingInterval;
use App\Enums\PlatformCapability;
use App\Filament\Platform\Concerns\InteractsWithPlatform;
use App\Models\BillingAgreement;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Platform\PlatformDirectory;
use App\Services\Platform\TenantCommercialService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Programme Phase 2 (PB-006): every customer's negotiated deal and the approval queue. Sales
 * proposes (agreements.propose), finance or an owner approves — never the proposer
 * (agreements.approve); TenantCommercialService → AgreementService decides everything.
 */
class Agreements extends Page implements HasTable
{
    use InteractsWithPlatform;
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Commercial';

    protected static ?string $title = 'Agreements';

    public static function canAccess(): bool
    {
        return self::allows(PlatformCapability::CommercialView);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => app(PlatformDirectory::class)->agreements())
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('tenant.name')->label('Tenant')->description(fn (BillingAgreement $record): ?string => $record->tenant?->slug)->searchable(),
                TextColumn::make('reference')->searchable(),
                TextColumn::make('planVersion.plan.name')->label('Package')->description(fn (BillingAgreement $record): string => "v{$record->planVersion?->version}"),
                TextColumn::make('amount_minor')->label('Price')
                    ->state(fn (BillingAgreement $record): string => "{$record->money()->format()} / {$record->interval->label()}")
                    ->description(fn (BillingAgreement $record): ?string => $record->listMoney() === null ? null : 'List '.$record->listMoney()->format().($record->discountPercent() === null ? '' : " − {$record->discountPercent()} %")),
                TextColumn::make('starts_on')->label('Term')->date()
                    ->description(fn (BillingAgreement $record): string => $record->ends_on === null ? 'Open-ended' : 'to '.$record->ends_on->toFormattedDateString().' · '.($record->renewal === AgreementRenewal::AutoRenew ? 'auto-renews' : 'expires')),
                TextColumn::make('payment_terms_days')->label('Payment terms')->formatStateUsing(fn (int $state): string => $state === 0 ? 'On issue' : "{$state} days"),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (AgreementStatus $state): string => $state->label())
                    ->color(fn (AgreementStatus $state): string => $state->color()),
                TextColumn::make('proposer.name')->label('Proposed by')->description(fn (BillingAgreement $record): ?string => $record->decider === null ? null : "Decided by {$record->decider->name}"),
            ])
            ->filters([
                SelectFilter::make('status')->options(collect(AgreementStatus::cases())->mapWithKeys(fn (AgreementStatus $status): array => [$status->value => $status->label()])->all()),
            ])
            ->headerActions([
                Action::make('propose')
                    ->label('Propose agreement')
                    ->icon('heroicon-o-document-plus')
                    ->visible(fn (): bool => $this->permits(PlatformCapability::AgreementsPropose))
                    ->modalDescription('WHAT: a customer\'s negotiated price, term and payment terms, separate from the catalog. WHEN: nothing changes until someone else approves it; it then bills from its start date. RESULT: the tenant is subscribed under it, or its subscription moves to these terms from the next billing period (issued invoices never change). REVERSIBLE: withdraw it before it starts; afterwards, propose an amendment.')
                    ->schema([
                        Select::make('tenant_id')->label('Tenant')->options(fn (): array => app(PlatformDirectory::class)->agreementTenantOptions())->searchable()->required(),
                        TextInput::make('reference')->label('Contract reference')->required()->maxLength(120),
                        Select::make('plan_version_id')->label('Package')->options(fn (): array => app(PlatformDirectory::class)->agreementPlanOptions())->required(),
                        Select::make('currency')->options(fn (): array => collect((array) config('billing.currencies'))->keys()->mapWithKeys(fn (string $code): array => [$code => $code])->all())->required(),
                        Select::make('interval')->options(collect(BillingInterval::cases())->mapWithKeys(fn (BillingInterval $interval): array => [$interval->value => $interval->label()])->all())->required(),
                        Radio::make('pricing')->options(['amount' => 'Negotiated amount', 'discount' => 'Discount off the list price'])->default('amount')->required()->live(),
                        TextInput::make('amount')->label('Amount per interval')->helperText('For example 45000.00')->required(fn (Get $get): bool => $get('pricing') === 'amount')->visible(fn (Get $get): bool => $get('pricing') === 'amount'),
                        TextInput::make('discount_percent')->label('Discount (%)')->helperText('Up to two decimals, for example 12.5')->required(fn (Get $get): bool => $get('pricing') === 'discount')->visible(fn (Get $get): bool => $get('pricing') === 'discount'),
                        DatePicker::make('starts_on')->label('Starts on')->required()->native(false)->minDate(today()),
                        DatePicker::make('ends_on')->label('Term ends on')->native(false)->helperText('Empty: no fixed term'),
                        Select::make('renewal')->options(collect(AgreementRenewal::cases())->mapWithKeys(fn (AgreementRenewal $renewal): array => [$renewal->value => $renewal->label()])->all())->default(AgreementRenewal::AutoRenew->value)->required(),
                        TextInput::make('payment_terms_days')->label('Payment terms (days)')->numeric()->integer()->minValue(0)->maxValue(365)->default(0)->required(),
                        TextInput::make('notice_days')->label('Notice period (days)')->numeric()->integer()->minValue(0)->maxValue(365),
                        Textarea::make('notes')->maxLength(5000),
                        Textarea::make('reason')->required()->maxLength(255),
                    ])
                    ->action(function (array $data): void {
                        $tenant = Tenant::query()->findOrFail((int) $data['tenant_id']);
                        $terms = [
                            'reference' => (string) $data['reference'],
                            'plan_version_id' => (int) $data['plan_version_id'],
                            'currency' => (string) $data['currency'],
                            'interval' => (string) $data['interval'],
                            'amount' => $data['pricing'] === 'amount' ? ($data['amount'] ?? null) : null,
                            'discount_percent' => $data['pricing'] === 'discount' ? ($data['discount_percent'] ?? null) : null,
                            'starts_on' => (string) $data['starts_on'],
                            'ends_on' => $data['ends_on'] ?? null,
                            'renewal' => (string) $data['renewal'],
                            'payment_terms_days' => (int) $data['payment_terms_days'],
                            'notice_days' => filled($data['notice_days'] ?? null) ? (int) $data['notice_days'] : null,
                            'notes' => $data['notes'] ?? null,
                        ];

                        self::perform(fn (User $operator) => app(TenantCommercialService::class)->proposeAgreement($tenant, $terms, (string) $data['reason'], $operator), 'Agreement proposed for approval');
                    }),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label('Approve')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalDescription('The agreement bills from its start date — at once when that is today. Its price, term and payment terms then apply to the tenant\'s subscription from the next billing period.')
                    ->visible(fn (BillingAgreement $record): bool => $this->permits(PlatformCapability::AgreementsApprove) && $record->status === AgreementStatus::Proposed)
                    ->schema([Textarea::make('reason')->required()->maxLength(255)])
                    ->action(fn (BillingAgreement $record, array $data) => self::perform(fn (User $operator) => app(TenantCommercialService::class)->approveAgreement($record->tenant, $record->id, (string) $data['reason'], $operator), 'Agreement approved')),
                Action::make('reject')
                    ->label('Reject')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (BillingAgreement $record): bool => $this->permits(PlatformCapability::AgreementsApprove) && $record->status === AgreementStatus::Proposed)
                    ->schema([Textarea::make('reason')->required()->maxLength(255)])
                    ->action(fn (BillingAgreement $record, array $data) => self::perform(fn (User $operator) => app(TenantCommercialService::class)->rejectAgreement($record->tenant, $record->id, (string) $data['reason'], $operator), 'Agreement rejected')),
                Action::make('withdraw')
                    ->label('Withdraw')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->visible(fn (BillingAgreement $record): bool => $this->permits(PlatformCapability::AgreementsPropose) && $record->status->isPending())
                    ->schema([Textarea::make('reason')->required()->maxLength(255)])
                    ->action(fn (BillingAgreement $record, array $data) => self::perform(fn (User $operator) => app(TenantCommercialService::class)->withdrawAgreement($record->tenant, $record->id, (string) $data['reason'], $operator), 'Agreement withdrawn')),
            ])
            ->recordUrl(null);
    }
}
