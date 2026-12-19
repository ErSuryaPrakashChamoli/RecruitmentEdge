<?php

namespace App\Filament\Resources\InformationSheets\Actions;

use App\Enums\CommunicationChannel;
use App\Enums\InformationSheetStatus;
use App\Filament\Concerns\GuardsDomainExceptions;
use App\Filament\Resources\CandidateApplications\Pages\CreateCandidateApplication;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\InformationSheets\InformationSheetResource;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Http\Requests\Portal\SubmitInformationSheetRequest;
use App\Models\Candidate;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateSource;
use App\Models\RecruitmentRequisition;
use App\Services\CandidateDuplicateDetector;
use App\Services\DuplicateCandidateMatch;
use App\Services\InformationSheets\InformationSheetLinks;
use App\Services\InformationSheets\InformationSheetService;
use Closure;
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
 * Everything staff do with information forms: send one, share the link, send it again, and say whose a form is that
 * arrived with a known candidate's contact details. InformationSheetLinks and InformationSheetService do the work.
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
            ->modalDescription('They fill it in on their phone, take a photo and sign. It comes back to you.')
            ->modalSubmitActionLabel('Send')
            ->modalWidth('xl')
            ->fillForm(fn (): array => [
                ...($candidate?->only(['full_name', 'mobile', 'email']) ?? []),
                'requisition_id' => $candidate?->applications()->whereIn('requisition_id', array_keys(self::positions()))->latest('id')->value('requisition_id'),
                'channels' => [CommunicationChannel::Email->value],
            ])
            ->schema([
                TextInput::make('full_name')->label('Name')->required()->maxLength(255)->hidden($candidate !== null),
                Grid::make(2)->schema([
                    TextInput::make('mobile')->label('Mobile number')->tel()->maxLength(20)
                        ->requiredWithout('email')
                        ->validationMessages(['required_without' => 'Enter a mobile number or an email address.'])
                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            if (preg_match(SubmitInformationSheetRequest::MOBILE, (string) SubmitInformationSheetRequest::mobile($value)) !== 1) {
                                $fail('Enter a 10-digit mobile number.');
                            }
                        })
                        ->dehydrateStateUsing(fn (?string $state): ?string => SubmitInformationSheetRequest::mobile($state)),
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
                self::whatsApp(app(InformationSheetLinks::class)->message(app(InformationSheetLinks::class)->forRecruiter(auth()->user()->employee))),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /**
     * The link sent to one person, to copy or pass on by WhatsApp (SharesInformationForm).
     */
    public static function share(): Action
    {
        return Action::make('shareForm')
            ->modalHeading(fn (array $arguments): string => 'Form link for '.self::waiting($arguments)->full_name)
            ->modalDescription(fn (array $arguments): string => 'Only for this person. It works until '.self::waiting($arguments)->expires_at->format('j M Y').'.')
            ->modalWidth('xl')
            ->schema(fn (array $arguments): array => [self::linkField(app(InformationSheetLinks::class)->forSheet(self::waiting($arguments)))])
            ->extraModalFooterActions(function (array $arguments): array {
                $sheet = self::waiting($arguments);
                $links = app(InformationSheetLinks::class);

                return [self::whatsApp($links->message($links->forSheet($sheet), $sheet->full_name), $sheet->mobile)];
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
        return [self::addToMatched(), self::addAsNew(), self::openCandidate(), self::sendAgain(), self::showLink()];
    }

    private static function sendAgain(): Action
    {
        return Action::make('sendAgain')
            ->label('Send again')
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->visible(fn (CandidateInformationSheet $record): bool => $record->submitted_at === null && (bool) auth()->user()?->can('update', $record))
            ->modalHeading(fn (CandidateInformationSheet $record): string => "Send the form to {$record->full_name} again")
            ->modalDescription('The same link, valid for another '.InformationSheetLinks::VALID_DAYS.' days.')
            ->modalSubmitActionLabel('Send')
            ->modalWidth('lg')
            ->fillForm(fn (CandidateInformationSheet $record): array => ['channels' => filled($record->email) ? [CommunicationChannel::Email->value] : []])
            ->schema([self::channels()])
            ->action(function (CandidateInformationSheet $record, array $data, Component $livewire): void {
                self::guarded('Form not sent', fn (): CandidateInformationSheet => app(InformationSheetLinks::class)->sendAgain($record, self::chosenChannels($data)));

                self::sent($record, $data, $livewire);
            });
    }

    private static function showLink(): Action
    {
        return Action::make('showLink')
            ->label('Copy link or WhatsApp')
            ->icon('heroicon-o-link')
            ->color('gray')
            ->visible(fn (CandidateInformationSheet $record): bool => $record->status() === InformationSheetStatus::Waiting && (bool) auth()->user()?->can('update', $record))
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

    private static function channels(): CheckboxList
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
     * The sheet a share window is open for. The id comes back from the browser, so it is looked up in the user's scope.
     *
     * @param  array<string, mixed>  $arguments
     */
    private static function waiting(array $arguments): CandidateInformationSheet
    {
        $sheet = InformationSheetResource::getEloquentQuery()->whereNotNull('sent_at')->whereNull('submitted_at')->with('recruiter')->findOrFail($arguments['sheet'] ?? null);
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
