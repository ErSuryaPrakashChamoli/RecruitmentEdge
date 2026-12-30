<?php

namespace App\Filament\Resources\Offers\Pages;

use App\Filament\Concerns\GuardsDomainExceptions;
use App\Filament\Resources\Offers\Actions\SalaryApprovalActions;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\Offers\Schemas\OfferForm;
use App\Filament\Resources\Offers\Tables\OffersTable;
use App\Models\Offer;
use App\Services\OfferService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EditOffer extends EditRecord
{
    use GuardsDomainExceptions;

    protected static string $resource = OfferResource::class;

    protected function getHeaderActions(): array
    {
        return [
            SalaryApprovalActions::send(),
            OffersTable::releaseAction(),
            OffersTable::sendOfferLinkAction(),
            OffersTable::copyOfferLinkAction(),
            OffersTable::requestRevisionAction(),
            OffersTable::customizeOfferLetterAction(),
            OffersTable::resetOfferLetterAction(),
            OffersTable::downloadOfferLetterAction(),
            OffersTable::downloadSignedLetterAction(),
            OffersTable::makeSignedLetterAction(),
            SalaryApprovalActions::open(),
            SalaryApprovalActions::takeBack(),
            DeleteAction::make(),
        ];
    }

    /**
     * Once the salary is approved the offer goes out as it is: the whole form is only to be read (owner, 2026-12-25).
     */
    public function form(Schema $schema): Schema
    {
        return parent::form($schema)->disabled(fn (): bool => $this->isLocked());
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->hidden(fn (): bool => $this->isLocked());
    }

    private function isLocked(): bool
    {
        /** @var Offer $offer */
        $offer = $this->getRecord();

        return $offer->isLockedByApproval();
    }

    /**
     * The candidate as RMS has them now, to be checked. An offer made before it had a department and employment type of its
     * own shows the requisition's.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Offer $offer */
        $offer = $this->getRecord();
        $requisition = $offer->candidateApplication?->requisition;

        return [
            ...$data,
            ...OfferForm::candidateDefaults($offer->candidateApplication),
            'department_id' => $data['department_id'] ?? $requisition?->department_id,
            'employment_type' => $data['employment_type'] ?? $requisition?->employment_type?->value,
        ];
    }

    /**
     * Phase 8.9 (P89-DQ-004): saved through OfferService::updateTerms(), which decides on the offer's
     * latest committed status under its row lock — a form opened on a Draft cannot change the terms of
     * an offer that was released meanwhile.
     *
     * @param  Offer  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $candidate = OfferForm::candidateDetailsIn($data);
        $data = array_diff_key($data, OfferForm::CANDIDATE);

        return static::guarded('Not saved', fn (): Model => DB::transaction(function () use ($record, $data, $candidate): Model {
            if ($candidate !== []) {
                app(OfferService::class)->correctCandidate($record->candidateApplication, $candidate, auth()->user());
            }

            return app(OfferService::class)->updateTerms($record, $data, auth()->user());
        }));
    }
}
