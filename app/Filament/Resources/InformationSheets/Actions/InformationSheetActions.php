<?php

namespace App\Filament\Resources\InformationSheets\Actions;

use App\Enums\CommunicationChannel;
use App\Enums\InformationSheetStatus;
use App\Filament\Concerns\GuardsDomainExceptions;
use App\Filament\Resources\CandidateApplications\Pages\CreateCandidateApplication;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\InformationSheets\InformationSheetResource;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Filament\Support\MobileInput;
use App\Filament\Support\NameInput;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateSource;
use App\Models\RecruitmentRequisition;
use App\Services\CandidateDuplicateDetector;
use App\Services\DuplicateCandidateMatch;
use App\Services\InformationSheets\InformationSheetFields;
use App\Services\InformationSheets\InformationSheetLinks;
use App\Services\InformationSheets\InformationSheetService;
use App\Services\Metrics\MetricPeriod;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Arr;
use Livewire\Component;

/**
 * Everything staff do with information forms: send one, share the link, send it again, ask for changes in one that came
 * in, and say whose a form is that arrived with a known candidate's contact details. InformationSheetLinks and InformationSheetService do the work.
 */
class InformationSheetActions
{
    use GuardsDomainExceptions;

    /**
     * "Send form to a candidate"; on a candidate's own page it goes to that candidate and comes back to their record.
     */
    public static function send(?Candidate $candidate = null): Action
    {
        return Action::make('sendForm')
            ->label($candidate === null ? 'Send form to a candidate' : 'Send information form')
            ->icon('heroicon-o-paper-airplane')
            ->visible(fn (): bool => (bool) auth()->user()?->can('create', CandidateInformationSheet::class)
                && ($candidate === null || (bool) auth()->user()?->can('update', $candidate)))
            ->modalHeading($candidate === null ? 'Send the information form' : "Send the information form to {$candidate->full_name}")
            ->modalDescription('They fill it in on their phone, take a photo and sign. The link works for '.InformationSheetLinks::VALID_HOURS.' hours, and the form comes back to you.')
            ->modalSubmitActionLabel('Send')
            ->modalWidth('xl')
            ->fillForm(fn (): array => [
                ...($candidate?->only(['full_name', 'mobile', 'email']) ?? []),
                'requisition_id' => $candidate?->applications()->whereIn('requisition_id', array_keys(self::positions()))->latest('id')->value('requisition_id'),
                'channels' => [CommunicationChannel::Email->value],
            ])
            ->schema([
                NameInput::make('full_name')->label('Name')->required()->hidden($candidate !== null),
                Grid::make(2)->schema([
                    MobileInput::make('mobile')->label('Mobile number')
                        ->requiredWithout('email')
                        ->validationMessages(['required_without' => 'Enter a mobile number or an email address.']),
                    TextInput::make('email')->label('Email address')->email()->maxLength(255),
                ])->hidden($candidate !== null),
                Select::make('requisition_id')
                    ->label('Position')
                    ->options(fn (): array => self::positions())
                    ->searchable()
                    ->placeholder('Let the candidate choose')
                    ->helperText('With a position, they are applied to it as soon as the form comes back.'),
                Select::make('source_id')
                    ->label('Source')
                    ->options(fn (): array => CandidateSource::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->placeholder('Ask the candidate')
                    ->hidden($candidate !== null),
                self::channels(),
            ])
            ->action(function (array $data, Component $livewire) use ($candidate): void {
                if (filled($data['requisition_id'] ?? null)) {
                    CreateCandidateApplication::ensureRequisitionAcceptsApplications($data['requisition_id']);
                }

                if ($candidate === null) {
                    self::stopForKnownCandidate($data);
                }

                $sheet = self::guarded('Form not sent', fn (): CandidateInformationSheet => app(InformationSheetLinks::class)->send(
                    auth()->user()->employee,
                    [...($candidate?->only(['full_name', 'mobile', 'email']) ?? Arr::only($data, ['full_name', 'mobile', 'email', 'source_id'])), 'requisition_id' => $data['requisition_id'] ?? null],
                    self::chosenChannels($data),
                    $candidate,
                ));

                self::sent($sheet, $data, $livewire);
            });
    }

    /**
     * Asks an application's candidate for the form, ahead of an interview: the link they were already sent once more,
     * or a new one that comes back to the signed-in person.
     *
     * @param  array<string, mixed>  $data  the state of channels()
     */
    public static function sendFor(CandidateApplication $application, array $data, Component $livewire): void
    {
        abort_unless(self::canSendFor($application), 403);

        $links = app(InformationSheetLinks::class);
        $waiting = self::waitingFor($application);

        $sheet = self::guarded('Form not sent', fn (): CandidateInformationSheet => $waiting !== null
            ? $links->sendAgain($waiting, self::chosenChannels($data))
            : $links->send(
                auth()->user()->employee,
                [...$application->candidate->only(['full_name', 'mobile', 'email']), 'requisition_id' => $application->requisition_id],
                self::chosenChannels($data),
                $application->candidate,
            ));

        self::sent($sheet, $data, $livewire);
    }

    public static function canSendFor(CandidateApplication $application): bool
    {
        return (bool) auth()->user()?->can('create', CandidateInformationSheet::class)
            && (bool) auth()->user()?->can('update', $application->candidate);
    }

    /**
     * The form this candidate still has to fill in or change, when the signed-in person may send it again.
     */
    public static function waitingFor(CandidateApplication $application): ?CandidateInformationSheet
    {
        return InformationSheetResource::getEloquentQuery()
            ->with('recruiter')
            ->where('candidate_id', $application->candidate_id)
            ->whereNotNull('sent_at')
            ->latest('sent_at')
            ->get()
            ->first(fn (CandidateInformationSheet $sheet): bool => $sheet->isOpen() && (bool) auth()->user()?->can('update', $sheet));
    }

    /**
     * @return list<string>
     */
    public static function defaultChannels(?Candidate $candidate): array
    {
        return filled($candidate?->email) ? [CommunicationChannel::Email->value] : [];
    }

    /**
     * The signed-in recruiter's own link, for anyone: a WhatsApp group, a job advert, a walk-in.
     */
    public static function myLink(): Action
    {
        return Action::make('myFormLink')
            ->label('My form link')
            ->icon('heroicon-o-link')
            ->color('gray')
            ->visible(fn (): bool => (bool) auth()->user()?->can('create', CandidateInformationSheet::class))
            ->modalHeading('Your own form link')
            ->modalDescription('Share it with anyone. Every form filled in through this link comes to you only.')
            ->modalWidth('xl')
            ->schema(fn (): array => [self::linkField(app(InformationSheetLinks::class)->forRecruiter(auth()->user()->employee))])
            ->extraModalFooterActions(fn (): array => [
                self::whatsApp(app(InformationSheetLinks::class)->message(auth()->user()->employee)),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /**
     * The link sent to one person, to copy or pass on by WhatsApp (SharesInformationForm). The window often stays open
     * until the candidate has filled in the form; from then on it says so instead of offering the link.
     */
    public static function share(): Action
    {
        return Action::make('shareForm')
            ->modalHeading(function (array $arguments): string {
                $sheet = self::shared($arguments);

                return $sheet->isOpen() ? "Form link for {$sheet->full_name}" : "{$sheet->full_name} has filled in the form";
            })
            ->modalDescription(function (array $arguments): string {
                $sheet = self::shared($arguments);
                $receivedAt = $sheet->submitted_at?->timezone(MetricPeriod::timezone())->format('j M Y, g:i a');

                return match ($sheet->status()) {
                    InformationSheetStatus::Received => "It came in on {$receivedAt}. Close this window to carry on.",
                    InformationSheetStatus::NeedsCheck => "It came in on {$receivedAt} and needs a check first, because its mobile number or email already belongs to a candidate. Open it to say whose it is.",
                    default => 'Only for this person. '.self::linkState($sheet).'.',
                };
            })
            ->modalWidth('xl')
            ->schema(function (array $arguments): array {
                $sheet = self::shared($arguments);

                return $sheet->isOpen() ? [self::linkField(app(InformationSheetLinks::class)->forSheet($sheet))] : [];
            })
            ->extraModalFooterActions(function (array $arguments): array {
                $sheet = self::shared($arguments);
                $links = app(InformationSheetLinks::class);

                if (! $sheet->isOpen()) {
                    return [Action::make('openForm')->label('Open the form')->url(InformationSheetResource::getUrl('view', ['record' => $sheet]))];
                }

                return [self::whatsApp($links->messageFor($sheet), $sheet->mobile)];
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /**
     * What can be done with one form, in the order it happens.
     *
     * @return list<Action>
     */
    public static function forRecord(): array
    {
        return [self::addToMatched(), self::addAsNew(), self::openCandidate(), self::sendAgain(), self::askForChanges(), self::showLink()];
    }

    /**
     * The form's own page, where somebody has read it.
     *
     * @return list<Action>
     */
    public static function forPage(): array
    {
        return [...self::forRecord(), self::withdrawChanges(), self::showAadhaar()];
    }

    /**
     * Beside the form on the candidate's own page.
     *
     * @return list<Action>
     */
    public static function forCandidate(CandidateInformationSheet $sheet): array
    {
        return array_map(fn (Action $action): Action => $action->record($sheet)->size('sm'), [self::askForChanges(), self::showLink(), self::withdrawChanges(), self::showAadhaar()]);
    }

    /**
     * "The link works until 21 Dec, 3:15 pm", or that it no longer does, for a form the candidate still has to send.
     */
    public static function linkState(CandidateInformationSheet $sheet): string
    {
        return $sheet->linkWorks()
            ? 'The link works until '.$sheet->expires_at->timezone(MetricPeriod::timezone())->format('j M, g:i a')
            : 'The link has expired';
    }

    private static function sendAgain(): Action
    {
        return Action::make('sendAgain')
            ->label('Send again')
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->visible(fn (CandidateInformationSheet $record): bool => $record->submitted_at === null && (bool) auth()->user()?->can('update', $record))
            ->modalHeading(fn (CandidateInformationSheet $record): string => "Send the form to {$record->full_name} again")
            ->modalDescription('The same link, valid for another '.InformationSheetLinks::VALID_HOURS.' hours.')
            ->modalSubmitActionLabel('Send')
            ->modalWidth('lg')
            ->fillForm(fn (CandidateInformationSheet $record): array => ['channels' => filled($record->email) ? [CommunicationChannel::Email->value] : []])
            ->schema([self::channels()])
            ->action(function (CandidateInformationSheet $record, array $data, Component $livewire): void {
                self::guarded('Form not sent', fn (): CandidateInformationSheet => app(InformationSheetLinks::class)->sendAgain($record, self::chosenChannels($data)));

                self::sent($record, $data, $livewire);
            });
    }

    /**
     * Sends a filled-in form back for the parts the recruiter chooses; asked again while waiting, with the same choice to
     * start from. What is missing altogether is chosen already.
     */
    private static function askForChanges(): Action
    {
        $isWaiting = fn (CandidateInformationSheet $record): bool => $record->changes_requested_at !== null;

        return Action::make('askForChanges')
            ->label(fn (CandidateInformationSheet $record): string => $isWaiting($record) ? 'Ask again' : 'Ask for changes')
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->visible(fn (CandidateInformationSheet $record): bool => $record->submitted_at !== null && (bool) auth()->user()?->can('update', $record))
            ->modalHeading(fn (CandidateInformationSheet $record): string => "Send the form back to {$record->full_name}")
            ->modalDescription('Their link opens again for '.InformationSheetLinks::VALID_HOURS.' hours, only for what you choose here. The rest of the form stays as it is. They sign once more.')
            ->modalSubmitActionLabel('Send')
            ->modalWidth('lg')
            ->fillForm(fn (CandidateInformationSheet $record): array => [
                'parts' => $isWaiting($record) ? $record->changes_requested : InformationSheetFields::missingParts($record),
                'note' => $record->changes_note,
                'channels' => filled($record->email) ? [CommunicationChannel::Email->value] : [],
            ])
            ->schema([
                CheckboxList::make('parts')->label('What is missing or has to change?')->options(fn (): array => InformationSheetFields::parts())->columns(2)->required()
                    ->validationMessages(['required' => 'Choose what the candidate has to change.']),
                Textarea::make('note')->label('Message to the candidate')->placeholder('For example: the photo is too dark, please take it again in good light.')->rows(3)->maxLength(500),
                self::channels(),
            ])
            ->action(function (CandidateInformationSheet $record, array $data, Component $livewire): void {
                self::guarded('Form not sent', fn (): CandidateInformationSheet => app(InformationSheetLinks::class)->askForChanges($record, $data['parts'], $data['note'] ?? null, self::chosenChannels($data)));

                self::sent($record, $data, $livewire);
            });
    }

    private static function withdrawChanges(): Action
    {
        return Action::make('withdrawChanges')
            ->label('Keep the form as it is')
            ->icon('heroicon-o-check')
            ->color('gray')
            ->visible(fn (CandidateInformationSheet $record): bool => $record->status() === InformationSheetStatus::ChangesAsked && (bool) auth()->user()?->can('update', $record))
            ->requiresConfirmation()
            ->modalHeading('Go on without the changes?')
            ->modalDescription('The form counts as received again, as the candidate sent it. Their link stops working.')
            ->modalSubmitActionLabel('Keep the form')
            ->action(function (CandidateInformationSheet $record): void {
                self::guarded('Form not changed', fn () => app(InformationSheetLinks::class)->withdrawChanges($record));

                Notification::make()->title('The form counts as received')->success()->send();
            });
    }

    /**
     * The whole number, which pages show the last four digits of only. Every look is on record.
     */
    private static function showAadhaar(): Action
    {
        return Action::make('showAadhaar')
            ->label('Show Aadhaar number')
            ->icon('heroicon-o-identification')
            ->color('gray')
            ->visible(fn (CandidateInformationSheet $record): bool => filled($record->details()['personal']['aadhaar'] ?? null) && (bool) auth()->user()?->can('update', $record))
            ->modalHeading(fn (CandidateInformationSheet $record): string => "Aadhaar number of {$record->full_name}")
            ->modalWidth('md')
            ->fillForm(function (CandidateInformationSheet $record): array {
                AuditLog::record($record, 'information_sheet_aadhaar_viewed', null, null);

                return ['aadhaar' => trim(chunk_split($record->details()['personal']['aadhaar'], 4, ' '))];
            })
            ->schema([TextInput::make('aadhaar')->label('Aadhaar number')->readOnly()->dehydrated(false)])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    private static function showLink(): Action
    {
        return Action::make('showLink')
            ->label('Copy link or WhatsApp')
            ->icon('heroicon-o-link')
            ->color('gray')
            ->visible(fn (CandidateInformationSheet $record): bool => $record->linkWorks() && (bool) auth()->user()?->can('update', $record))
            ->action(fn (CandidateInformationSheet $record, Component $livewire) => $livewire->showFormLink($record));
    }

    private static function openCandidate(): Action
    {
        return Action::make('openCandidate')
            ->label('Open candidate')
            ->icon('heroicon-o-user')
            ->visible(fn (CandidateInformationSheet $record): bool => $record->candidate !== null && (bool) auth()->user()?->can('view', $record->candidate))
            ->url(fn (CandidateInformationSheet $record): string => CandidateResource::getUrl('view', ['record' => $record->candidate_id]));
    }

    private static function addToMatched(): Action
    {
        return Action::make('addToMatched')
            ->label('Same person')
            ->icon('heroicon-o-check')
            ->visible(fn (CandidateInformationSheet $record): bool => $record->status() === InformationSheetStatus::NeedsCheck
                && $record->matchedCandidate !== null
                && (bool) auth()->user()?->can('update', $record)
                && (bool) auth()->user()?->can('update', $record->matchedCandidate))
            ->requiresConfirmation()
            ->modalHeading(fn (CandidateInformationSheet $record): string => "Add this form to {$record->matchedCandidate?->full_name}?")
            ->modalDescription(fn (CandidateInformationSheet $record): string => "The form joins {$record->matchedCandidate?->candidate_code} and updates their work, salary and education. Their name, mobile number and email stay as they are.")
            ->modalSubmitActionLabel('Add to this candidate')
            ->action(function (CandidateInformationSheet $record, Component $livewire): void {
                $sheet = self::guarded('Form not added', fn (): CandidateInformationSheet => app(InformationSheetService::class)->addToMatched($record, auth()->user()));

                Notification::make()->title('Form added to the candidate')->success()->send();
                $livewire->redirect(CandidateResource::getUrl('view', ['record' => $sheet->candidate_id]));
            });
    }

    private static function addAsNew(): Action
    {
        return Action::make('addAsNew')
            ->label('Different person')
            ->icon('heroicon-o-user-plus')
            ->color('gray')
            ->visible(fn (CandidateInformationSheet $record): bool => $record->status() === InformationSheetStatus::NeedsCheck
                && (bool) auth()->user()?->can('update', $record)
                && (bool) auth()->user()?->can('candidates.override-duplicate'))
            ->modalHeading('Create a new candidate from this form')
            ->modalDescription('The mobile number or email already belongs to another candidate. Say why this is somebody else; it is kept on record.')
            ->modalSubmitActionLabel('Create candidate')
            ->modalWidth('lg')
            ->schema([Textarea::make('reason')->label('Why is this a different person?')->placeholder('For example: brothers who share one mobile number')->required()->maxLength(500)])
            ->action(function (CandidateInformationSheet $record, array $data, Component $livewire): void {
                $sheet = self::guarded('Candidate not created', fn (): CandidateInformationSheet => app(InformationSheetService::class)->addAsNew($record, auth()->user(), $data['reason']));

                Notification::make()->title('Candidate created')->success()->send();
                $livewire->redirect(CandidateResource::getUrl('view', ['record' => $sheet->candidate_id]));
            });
    }

    public static function channels(): CheckboxList
    {
        return CheckboxList::make('channels')
            ->label('Send by')
            ->options([CommunicationChannel::Email->value => 'Email', CommunicationChannel::Sms->value => 'Text message (SMS)'])
            ->disableOptionWhen(fn (string $value): bool => $value === CommunicationChannel::Sms->value && ! app(InformationSheetLinks::class)->canText())
            ->helperText(app(InformationSheetLinks::class)->canText()
                ? 'You can also share the link on WhatsApp in the next step.'
                : 'Text messages are not set up yet. You can share the link on WhatsApp in the next step.')
            ->columns(2);
    }

    private static function linkField(string $link): TextInput
    {
        return TextInput::make('link')->label('Link')->default($link)->readOnly()->dehydrated(false)->copyable(copyMessage: 'Link copied');
    }

    private static function whatsApp(string $message, ?string $mobile = null): Action
    {
        return Action::make('whatsApp')
            ->label('Share on WhatsApp')
            ->icon('heroicon-m-chat-bubble-left-right')
            ->url(app(InformationSheetLinks::class)->whatsAppUrl($message, $mobile), shouldOpenInNewTab: true);
    }

    /**
     * The sheet a share window is open for, filled in or not: the window is read again on every request, so leaving out
     * a form that has come in would turn the whole page into a 404. The id comes back from the browser, so it is looked
     * up in the user's scope.
     *
     * @param  array<string, mixed>  $arguments
     */
    private static function shared(array $arguments): CandidateInformationSheet
    {
        $sheet = InformationSheetResource::getEloquentQuery()->whereNotNull('sent_at')->with('recruiter')->findOrFail($arguments['sheet'] ?? null);
        abort_unless((bool) auth()->user()?->can('update', $sheet), 403);

        return $sheet;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<CommunicationChannel>
     */
    private static function chosenChannels(array $data): array
    {
        return array_values(array_map(CommunicationChannel::from(...), $data['channels'] ?? []));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function sent(CandidateInformationSheet $sheet, array $data, Component $livewire): void
    {
        self::chosenChannels($data) === []
            ? Notification::make()->title('Link ready')->body('Share it with the candidate.')->success()->send()
            : Notification::make()->title("Form sent to {$sheet->full_name}")->success()->send();

        $livewire->showFormLink($sheet);
    }

    /**
     * Somebody who is already a candidate gets the form from their own page, so what they write joins their record. A
     * candidate the user may not open is not mentioned: the form can go out, and is held for a check when it comes back.
     *
     * @param  array<string, mixed>  $data
     */
    private static function stopForKnownCandidate(array $data): void
    {
        $known = app(CandidateDuplicateDetector::class)->strongMatches($data)
            ->map(fn (DuplicateCandidateMatch $match): Candidate => $match->candidate)
            ->first(fn (Candidate $candidate): bool => (bool) auth()->user()?->can('view', $candidate));

        if ($known === null) {
            return;
        }

        Notification::make()
            ->title("{$known->full_name} is already a candidate")
            ->body('Open their page and use "Send information form" there, so the answers go to their record.')
            ->warning()
            ->persistent()
            ->actions([Action::make('open')->label("Open {$known->candidate_code}")->url(CandidateResource::getUrl('view', ['record' => $known]))])
            ->send();

        throw new Halt;
    }

    /**
     * @return array<int, string>
     */
    private static function positions(): array
    {
        return RecruitmentRequisitionResource::applicationTargetQuery()
            ->with(['designation', 'location'])
            ->latest('recruitment_requisitions.id')
            ->get()
            ->mapWithKeys(fn (RecruitmentRequisition $requisition): array => [
                $requisition->id => collect([$requisition->designation?->name, $requisition->location?->name, $requisition->code])->filter()->implode(' · '),
            ])
            ->all();
    }
}
