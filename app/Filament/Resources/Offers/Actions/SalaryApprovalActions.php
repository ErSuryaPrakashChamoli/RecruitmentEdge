<?php

namespace App\Filament\Resources\Offers\Actions;

use App\Enums\SalaryApprovalStatus;
use App\Filament\Concerns\GuardsDomainExceptions;
use App\Filament\Resources\Offers\Schemas\SalaryProofFields;
use App\Filament\Resources\SalaryApprovals\SalaryApprovalResource;
use App\Filament\Support\SalaryApprovalTrail;
use App\Filament\Support\SalaryBreakupPanel;
use App\Models\Offer;
use App\Models\SalaryApproval;
use App\Services\OfferCompensation;
use App\Services\OfferService;
use App\Services\Salary\OfferSalary;
use App\Services\Salary\SalaryBreakup;
use App\Services\SalaryApprovals\SalaryApprovals;
use App\Services\SalaryApprovals\SalaryApprovalService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\Width;

/**
 * What whoever manages an offer does about the approval of its salary: send it, follow it, and take it back.
 */
final class SalaryApprovalActions
{
    use GuardsDomainExceptions;

    public static function send(): Action
    {
        return Action::make('sendSalaryForApproval')
            ->label('Send salary for approval')
            ->icon('heroicon-o-check-badge')
            ->color('warning')
            ->visible(fn (Offer $record): bool => self::canBeSent($record) && (bool) auth()->user()?->can('sendForApproval', $record))
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalDescription(fn (Offer $record): string => 'The approvers see the whole salary and can change it, with what the candidate brings, earns and expects, their interview feedback and the papers you add. Once the last level has approved it, you send the offer with exactly that salary.')
            ->schema([
                Section::make('Salary')
                    ->description(fn (Offer $record): string => 'CTC '.OfferCompensation::describe((float) $record->offered_ctc))
                    ->schema([
                        SalaryBreakupPanel::make(
                            fn (Offer $record): ?SalaryBreakup => $record->shownBreakup(SalaryBreakup::fromArray(app(OfferSalary::class)->settle($record->only(OfferSalary::DEPENDS_ON), $record->candidateApplication, $record)['salary_breakup'] ?? null)),
                            'This offer has no salary breakup.',
                        ),
                    ]),
                Section::make('Who approves it')->schema([SalaryApprovalTrail::make(fn () => null)]),
                SalaryProofFields::make(),
                self::note(),
            ])
            ->modalSubmitActionLabel('Send for approval')
            ->action(function (Offer $record, array $data): void {
                self::guarded('Not sent for approval', fn () => app(OfferService::class)->sendForApproval($record, auth()->user(), $data['note'] ?? null, SalaryProofFields::in($data)));
                self::said($record);
            });
    }

    public static function note(): Textarea
    {
        return Textarea::make('note')
            ->label('Note for the approvers')
            ->placeholder('For example, what the candidate earns now and why you propose this')
            ->rows(2)
            ->maxLength(1000);
    }

    /**
     * @param  Closure|null  $approval  gives the request; without it, that of the offer the action is on
     */
    public static function takeBack(?Closure $approval = null): Action
    {
        $approval ??= fn (Offer $record): ?SalaryApproval => $record->latestSalaryApproval();
        $isApproved = fn (Action $action): bool => $action->evaluate($approval)?->status === SalaryApprovalStatus::Approved;

        return Action::make('takeSalaryBack')
            ->label(fn (Action $action): string => $isApproved($action) ? 'Change approved salary' : 'Take salary back')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->visible(fn (Action $action): bool => ($request = $action->evaluate($approval)) !== null && (bool) auth()->user()?->can('takeBack', $request))
            ->modalDescription(fn (Action $action): string => $isApproved($action)
                ? 'The approval ends here. You can then change the salary and everything else on the offer, and it needs approval again from the first level.'
                : 'It leaves the approvers. You can then change it and send it again from the first level.')
            ->schema([Textarea::make('reason')->label('Why')->required()->rows(2)->maxLength(500)])
            ->modalSubmitActionLabel(fn (Action $action): string => $isApproved($action) ? 'End the approval' : 'Take it back')
            ->action(function (Action $action, array $data) use ($approval): void {
                self::guarded('Not taken back', fn () => app(SalaryApprovalService::class)->takeBack($action->evaluate($approval), auth()->user(), $data['reason']));
                $action->getRecord()?->unsetRelation('salaryApprovals');
                Notification::make()->title('You can change the offer now')->success()->send();
            });
    }

    /**
     * @param  Closure|null  $approval  gives the request; without it, that of the offer the action is on
     */
    public static function addProofs(?Closure $approval = null): Action
    {
        $approval ??= fn (Offer $record): ?SalaryApproval => $record->latestSalaryApproval();

        return Action::make('addSalaryProofs')
            ->label('Add supporting documents')
            ->icon('heroicon-o-paper-clip')
            ->color('gray')
            ->visible(fn (Action $action): bool => ($request = $action->evaluate($approval)) !== null && (bool) auth()->user()?->can('addProofs', $request))
            ->modalDescription('The approvers see them on the salary at once. The salary itself does not change.')
            ->schema([SalaryProofFields::make(always: true)->defaultItems(1)])
            ->modalSubmitActionLabel('Add')
            ->action(function (Action $action, array $data) use ($approval): void {
                self::guarded('Not added', fn () => app(OfferService::class)->addSalaryProofs($action->evaluate($approval), auth()->user(), SalaryProofFields::in($data)));
                Notification::make()->title('Supporting documents added')->success()->send();
            });
    }

    public static function open(): Action
    {
        return Action::make('openSalaryApproval')
            ->label('Salary approval')
            ->icon('heroicon-o-check-badge')
            ->color('gray')
            ->visible(fn (Offer $record): bool => ($approval = $record->latestSalaryApproval()) !== null && (bool) auth()->user()?->can('view', $approval))
            ->url(fn (Offer $record): string => SalaryApprovalResource::getUrl('view', ['record' => $record->latestSalaryApproval()]));
    }

    /**
     * Whether the salary of this offer still has to be sent to the approvers, for the first time or again.
     */
    public static function canBeSent(Offer $offer): bool
    {
        return $offer->termsAreEditable()
            && ! ($offer->latestSalaryApproval()?->status->holdsTheSalary() ?? false)
            && app(SalaryApprovals::class)->areNeeded();
    }

    public static function said(Offer $offer): void
    {
        $approval = $offer->unsetRelation('salaryApprovals')->latestSalaryApproval();

        Notification::make()
            ->title('Salary sent for approval')
            ->body($approval !== null ? 'It is '.SalaryApprovals::whereItWaits($approval).'. You are told once it is decided.' : null)
            ->success()
            ->send();
    }
}
