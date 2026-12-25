<?php

namespace App\Filament\Resources\Offers\Pages;

use App\Filament\Concerns\GuardsDomainExceptions;
use App\Filament\Resources\CandidateApplications\Schemas\ApplicationPicker;
use App\Filament\Resources\Offers\Actions\SalaryApprovalActions;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\Offers\Schemas\OfferForm;
use App\Filament\Resources\Offers\Schemas\SalaryProofFields;
use App\Models\CandidateApplication;
use App\Services\OfferService;
use App\Services\SalaryApprovals\SalaryApprovals;
use App\Services\SequenceCodeGenerator;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreateOffer extends CreateRecord
{
    use GuardsDomainExceptions;

    protected static string $resource = OfferResource::class;

    /**
     * The applications' "Raise Offer" action links here with ?application={id}. Pre-selects that
     * application (and its requisition's designation/location) so nobody has to look up the code.
     * Unknown or out-of-scope ids are ignored; the form's own rule re-checks scope on submit.
     */
    protected function afterFill(): void
    {
        $application = ApplicationPicker::selectableApplications()
            ->with('requisition')
            ->find(request()->integer('application'));

        if (! $application instanceof CandidateApplication) {
            return;
        }

        $this->data = [
            ...$this->data,
            'candidate_application_id' => $application->id,
            ...OfferForm::requisitionDefaults($application),
            ...OfferForm::candidateDefaults($application),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['offer_code'] = app(SequenceCodeGenerator::class)->next('OFR');
        $data['created_by'] = Filament::auth()->user()?->employee_id;

        return $data;
    }

    /**
     * Routed through OfferService: the offer starts as Initiated, with its status history, and the application's stage
     * follows it. Where salaries are approved first, it stays a draft and its salary goes to the first level. What the
     * recruiter put right about the candidate is saved with it, or not at all, and so are the papers that go with the salary.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $note = $data[OfferForm::APPROVAL_NOTE] ?? null;
        $candidate = OfferForm::candidateDetailsIn($data);
        $proofs = SalaryProofFields::in($data);
        $data = array_diff_key($data, [OfferForm::APPROVAL_NOTE => true, SalaryProofFields::FIELD => true, ...OfferForm::CANDIDATE]);

        return self::guarded('Offer could not be created', fn () => DB::transaction(function () use ($data, $note, $candidate, $proofs): Model {
            if ($candidate !== []) {
                app(OfferService::class)->correctCandidate(CandidateApplication::query()->findOrFail($data['candidate_application_id']), $candidate, Filament::auth()->user());
            }

            return $this->needsApproval()
                ? app(OfferService::class)->propose($data, Filament::auth()->user(), $note, $proofs)
                : app(OfferService::class)->raise($data, Filament::auth()->user()?->employee);
        }));
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label(fn (): string => $this->needsApproval() ? 'Send salary for approval' : 'Create');
    }

    protected function getCreateAnotherFormAction(): Action
    {
        $action = parent::getCreateAnotherFormAction();

        return $this->needsApproval() ? $action->label('Send & create another') : $action;
    }

    protected function getCreatedNotification(): ?Notification
    {
        if (! $this->needsApproval()) {
            return parent::getCreatedNotification();
        }

        SalaryApprovalActions::said($this->getRecord());

        return null;
    }

    private function needsApproval(): bool
    {
        return app(SalaryApprovals::class)->areNeeded();
    }
}
