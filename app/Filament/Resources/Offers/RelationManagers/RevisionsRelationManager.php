<?php

namespace App\Filament\Resources\Offers\RelationManagers;

use App\Enums\OfferRevisionStatus;
use App\Filament\Concerns\GuardsDomainExceptions;
use App\Filament\Resources\Offers\Tables\OffersTable;
use App\Filament\Resources\SalaryApprovals\SalaryApprovalResource;
use App\Filament\Support\SalaryBreakupPanel;
use App\Models\Offer;
use App\Models\OfferRevision;
use App\Services\OfferService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;

/**
 * Phase 8.3: every set of terms released or proposed for the offer. Revisions are requested from
 * the offer ("Request revision"), released here by someone with offers.release, or cancelled —
 * never edited, except by the approvers of its salary before that (SalaryApprovals). Terms are visible to whoever may manage the offer, like the offer itself.
 */
class RevisionsRelationManager extends RelationManager
{
    use GuardsDomainExceptions;

    protected static string $relationship = 'revisions';

    protected static ?string $title = 'Revisions';

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        $seesPay = fn (): bool => (bool) auth()->user()?->can('compensation.view');

        return $table
            // The relationship itself runs from the first revision to the last.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('salaryApproval')->reorder())
            ->recordTitleAttribute('revision')
            ->columns([
                TextColumn::make('revision')->prefix('#'),
                TextColumn::make('status')->badge()->formatStateUsing(fn (OfferRevisionStatus $state) => $state->label())->color(fn (OfferRevisionStatus $state) => $state->color()),
                TextColumn::make('offered_ctc')->label('CTC per year')->money()->visible($seesPay),
                TextColumn::make('variable_salary')->label('Variable pay per year')->money()->placeholder('—')->visible($seesPay)->toggleable(),
                TextColumn::make('fixed_salary')->label('Fixed pay per year')->money()->placeholder('—')->visible($seesPay)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('joining_bonus')->money()->placeholder('—')->visible($seesPay)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('expected_joining_date')->date()->toggleable(),
                TextColumn::make('reason')->wrap(),
                TextColumn::make('requester.name')->label('Requested by')->placeholder('—'),
                TextColumn::make('decided_at')->label('Decided')->dateTime()->placeholder('—'),
            ])
            ->recordActions([
                Action::make('salaryBreakup')
                    ->label('Salary breakup')
                    ->icon('heroicon-o-table-cells')
                    ->color('gray')
                    ->visible(fn (OfferRevision $record): bool => $record->salary_breakup !== null && $seesPay())
                    ->modalHeading(fn (OfferRevision $record): string => "Salary breakup, revision #{$record->revision}")
                    ->modalWidth(Width::TwoExtraLarge)
                    ->modalContent(fn (OfferRevision $record): View => SalaryBreakupPanel::render($record->breakup()))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
                Action::make('openSalaryApproval')
                    ->label('Salary approval')
                    ->icon('heroicon-o-check-badge')
                    ->color('gray')
                    ->visible(fn (OfferRevision $record): bool => $record->salaryApproval !== null && (bool) auth()->user()?->can('view', $record->salaryApproval))
                    ->url(fn (OfferRevision $record): string => SalaryApprovalResource::getUrl('view', ['record' => $record->salaryApproval])),
                Action::make('releaseRevision')
                    ->label('Release')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('warning')
                    ->visible(fn (OfferRevision $record): bool => $record->status === OfferRevisionStatus::Pending && (bool) auth()->user()?->can('release', $this->offer()))
                    ->requiresConfirmation()
                    ->modalDescription('The revised terms replace the released terms; the earlier release stays on record as superseded.')
                    ->schema([OffersTable::sendLinkChoice(), Textarea::make('remarks')->rows(2)])
                    ->action(function (OfferRevision $record, array $data): void {
                        self::guarded('Revision could not be released', fn () => app(OfferService::class)->releaseRevision($record, auth()->user(), $data['remarks'] ?? null, OffersTable::emailsLink($data)));
                        Notification::make()->title('Revised offer released')->success()->send();

                        if (! OffersTable::emailsLink($data)) {
                            OffersTable::linkToCopyNotice();
                        }
                    }),
                Action::make('cancelRevision')
                    ->label('Cancel')
                    ->icon('heroicon-o-x-mark')
                    ->color('gray')
                    ->visible(fn (OfferRevision $record): bool => in_array($record->status, OfferRevisionStatus::open(), true) && (bool) auth()->user()?->can('update', $this->offer()))
                    ->schema([Textarea::make('reason')->required()->rows(2)->maxLength(255)])
                    ->action(function (OfferRevision $record, array $data): void {
                        self::guarded('Revision could not be cancelled', fn () => app(OfferService::class)->cancelRevision($record, auth()->user(), $data['reason']));
                        Notification::make()->title('Revision cancelled')->success()->send();
                    }),
            ])
            ->headerActions([])
            ->toolbarActions([]);
    }

    private function offer(): Offer
    {
        /** @var Offer $offer */
        $offer = $this->getOwnerRecord();

        return $offer;
    }
}
