<?php

namespace App\Filament\Resources\CandidateJoinings\Pages;

use App\Filament\Resources\CandidateJoinings\Actions\AskForHandOverAction;
use App\Filament\Resources\CandidateJoinings\Actions\HandOverToHumiqAction;
use App\Filament\Resources\CandidateJoinings\Actions\RequestPreboardingAction;
use App\Filament\Resources\CandidateJoinings\Actions\SendLateDocumentsAction;
use App\Filament\Resources\CandidateJoinings\Actions\SendSignedLetterAction;
use App\Filament\Resources\CandidateJoinings\Actions\VerifyJoiningDetailsAction;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\CandidateJoinings\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\CandidateJoinings\Schemas\OnboardingDetailsForm;
use App\Filament\Resources\CandidateJoinings\Tables\CandidateJoiningsTable;
use App\Filament\Resources\Candidates\RelationManagers\DocumentsRelationManager as CandidateDocumentsRelationManager;
use App\Filament\Resources\JoiningAssetRequests\Actions\JoinerAssetActions;
use App\Models\CandidateJoining;
use App\Models\Offer;
use App\Models\User;
use App\Services\CandidateOnboardingService;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\Metrics\MetricPeriod;
use App\Services\OnboardingSections;
use DomainException;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;

/**
 * "Onboarding details" of a joining: what the HR team needs before the person is handed over — the employment details the
 * recruiter settles, the candidate's own, filled by them through the preboarding link or here, and their documents.
 */
class OnboardingDetails extends EditRecord
{
    protected static string $resource = CandidateJoiningResource::class;

    protected static ?string $title = 'Onboarding details';

    protected static ?string $breadcrumb = 'Onboarding details';

    public function getHeading(): string
    {
        return 'Onboarding details: '.$this->joining()->candidateApplication?->candidate?->full_name;
    }

    public function getSubheading(): string
    {
        $detail = app(CandidateOnboardingService::class)->of($this->joining()->candidateApplication->candidate);
        $on = fn (Carbon $moment): string => $moment->copy()->setTimezone(MetricPeriod::timezone())->format('d M Y, h:i A');

        $progress = match (true) {
            $detail->submitted_at !== null => "The candidate submitted their details on {$on($detail->submitted_at)}.",
            $detail->requested_at !== null => "Preboarding link sent on {$on($detail->requested_at)}. The candidate has not submitted yet."
                .($detail->reminded_at !== null ? " Last reminder: {$on($detail->reminded_at)}." : ''),
            default => 'The candidate has not been asked yet: send the preboarding link, or fill everything in here.',
        };

        return $progress.match (true) {
            $detail->details_verified_at !== null => " Details verified on {$on($detail->details_verified_at)}".($detail->detailsVerifiedBy !== null ? " by {$detail->detailsVerifiedBy->fullName()}" : '').'.',
            $detail->submitted_at !== null => ' Verify the documents and the details before you mark the candidate as joined.',
            default => '',
        };
    }

    public function form(Schema $schema): Schema
    {
        return OnboardingDetailsForm::configure($schema, function (CandidateJoining $joining): array {
            $handovers = app(HumiqHandovers::class);

            return [
                ...$handovers->missingDetails($joining),
                ...($handovers->placement($joining)?->placeProblems($handovers->required()) ?? []),
                ...($joining->isToCome() || $joining->awaitsHumiq() ? $handovers->unverified($joining) : []),
            ];
        });
    }

    /**
     * Shows what is still needed anew once a document in the table below was verified or rejected.
     */
    #[On(CandidateDocumentsRelationManager::DOCUMENTS_CHECKED)]
    public function refreshWhatIsNeeded(): void {}

    public function getRelationManagers(): array
    {
        return [DocumentsRelationManager::class];
    }

    protected function getHeaderActions(): array
    {
        return [
            RequestPreboardingAction::make(),
            CandidateJoiningsTable::confirmAction(),
            JoinerAssetActions::askAction(),
            VerifyJoiningDetailsAction::make(),
            CandidateJoiningsTable::markJoinedAction(),
            HandOverToHumiqAction::make(),
            AskForHandOverAction::make(),
            SendSignedLetterAction::make(),
            SendLateDocumentsAction::make(),
        ];
    }

    protected function getRedirectUrl(): ?string
    {
        return null;
    }

    protected function getSavedNotificationTitle(): string
    {
        return 'Onboarding details saved';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $joining = $this->joining();
        $candidate = $joining->candidateApplication->candidate;
        $details = app(CandidateOnboardingService::class)->of($candidate)->details();
        $address = (array) ($details['address'] ?? []);

        return [
            ...Arr::only($joining->attributesToArray(), ['shift_id', 'reporting_manager_id', 'humiq_position']),
            ...($joining->offer?->only(array_keys(Offer::HUMIQ)) ?? []),
            ...$details,
            'personal' => $details['personal'] ?? OnboardingSections::startingValues('personal'),
            'address' => ['current' => $address['current'] ?? OnboardingSections::startingValues('address'), 'permanent' => $address['permanent'] ?? OnboardingSections::startingValues('address')],
            'same_address' => array_filter($address['current'] ?? []) !== [] && $address['current'] == ($address['permanent'] ?? null),
            'is_fresher' => OnboardingSections::isFresher($candidate, $details),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var CandidateJoining $record */
        $actor = Filament::auth()->user();
        abort_unless($actor instanceof User, 403);

        $details = Arr::only($data, array_keys(OnboardingSections::LABELS));
        $details['is_fresher'] = (bool) ($data['is_fresher'] ?? false);

        if ($details['is_fresher']) {
            $details['previous_employment'] = [];
        }

        if ($data['same_address'] ?? false) {
            $details['address']['permanent'] = $details['address']['current'] ?? [];
        }

        try {
            DB::transaction(function () use ($record, $actor, $data, $details): void {
                app(HumiqHandovers::class)->saveEmployment($record, $actor, Arr::only($data, ['shift_id', 'reporting_manager_id', 'humiq_position', 'matches', ...array_keys(Offer::HUMIQ)]));
                app(CandidateOnboardingService::class)->save($record->candidateApplication->candidate, $details);
            });
        } catch (ValidationException $e) {
            // The form keeps its own state path.
            throw ValidationException::withMessages($this->onForm($e->errors()));
        } catch (DomainException $e) {
            Notification::make()->title('Not saved')->body($e->getMessage())->danger()->persistent()->send();

            throw new Halt;
        }

        return $record->refresh();
    }

    protected function afterSave(): void
    {
        // Tidied values (an identity number in capitals, empty rows left out) and the choices that are now matched.
        $this->fillForm();
    }

    /**
     * The service names row 0 of a section; the form keys its rows by their own ids.
     *
     * @param  array<string, list<string>>  $errors
     * @return array<string, list<string>>
     */
    private function onForm(array $errors): array
    {
        return collect($errors)->mapWithKeys(function (array $messages, string $key): array {
            $parts = explode('.', $key);

            if (isset(OnboardingSections::ROWS[$parts[0]], $parts[1])) {
                $parts[1] = array_keys((array) ($this->data[$parts[0]] ?? []))[(int) $parts[1]] ?? $parts[1];
            }

            return ['data.'.implode('.', $parts) => $messages];
        })->all();
    }

    private function joining(): CandidateJoining
    {
        /** @var CandidateJoining $joining */
        $joining = $this->getRecord();

        return $joining;
    }
}
