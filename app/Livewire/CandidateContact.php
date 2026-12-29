<?php

namespace App\Livewire;

use App\Enums\ActivityOutcome;
use App\Enums\ActivityType;
use App\Enums\ApplicationStatus;
use App\Enums\ContactApp;
use App\Filament\Pages\Profile;
use App\Filament\Resources\Interviews\Tables\InterviewsTable;
use App\Filament\Support\ContactDetailsFields;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\User;
use App\Services\RecruiterContact;
use App\Services\RecruitmentActivityService;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The phone, WhatsApp and email icons of one candidate. A click opens the person's own app (RecruiterContact) and asks
 * how it went; the answer is an activity logged through RecruitmentActivityService, so it shows in the timeline and
 * counts for the person who made the contact. Nothing is recorded without that answer.
 */
class CandidateContact extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    #[Locked]
    public int $candidateId;

    #[Locked]
    public ?int $applicationId = null;

    /**
     * With the number and address written out (the candidate page) instead of icons only.
     */
    #[Locked]
    public bool $chips = false;

    /**
     * With the settings button after the icons; off in a list, where it would repeat on every row.
     */
    #[Locked]
    public bool $settings = true;

    private ?Candidate $candidate = null;

    /**
     * @var Collection<int, CandidateApplication>|null
     */
    private ?Collection $applications = null;

    public function contactMadeAction(): Action
    {
        return Action::make('contactMade')
            ->visible(fn (): bool => $this->canLog())
            ->modalHeading(fn (array $arguments): string => match ($this->channel($arguments)) {
                ActivityType::Call => "Did you speak to {$this->candidate()?->full_name}?",
                ActivityType::WhatsApp => "Did you send the WhatsApp message to {$this->candidate()?->full_name}?",
                ActivityType::Email => "Did you send the email to {$this->candidate()?->full_name}?",
            })
            ->modalDescription(fn (array $arguments): HtmlString => $this->ownAddressNote($this->channel($arguments)))
            ->modalWidth(Width::Large)
            // The person is away in another app: a stray click on the way back must not lose the question.
            ->closeModalByClickingAway(false)
            ->modalSubmitActionLabel(fn (array $arguments): string => $this->channel($arguments) === ActivityType::Call ? 'Save' : 'Yes, save it')
            ->modalCancelActionLabel(fn (array $arguments): string => $this->channel($arguments) === ActivityType::Call ? 'I did not call' : 'No, not sent')
            ->schema(fn (array $arguments): array => [
                ...($this->channel($arguments) === ActivityType::Call && $this->scansToCall() && $this->candidate() !== null ? [$this->callCode($this->candidate())] : []),
                Radio::make('outcome')
                    ->label('What happened?')
                    ->options(collect(ActivityOutcome::cases())->mapWithKeys(fn (ActivityOutcome $outcome): array => [
                        $outcome->value => $outcome === ActivityOutcome::Connected ? 'Yes, we spoke' : $outcome->label(),
                    ]))
                    ->columns(2)
                    ->required()
                    ->visible($this->channel($arguments) === ActivityType::Call),
                Select::make('candidate_application_id')
                    ->label('About which position?')
                    ->options(fn (): array => $this->loggableApplications()->mapWithKeys(fn (CandidateApplication $application): array => [
                        $application->id => $application->application_code.' · '.($application->requisition?->designation?->name ?? $application->requisition?->code),
                    ])->all())
                    ->default(fn (): ?int => $this->loggableApplications()->first()?->id)
                    ->required()
                    ->visible(fn (): bool => $this->loggableApplications()->count() > 1),
                Textarea::make('remarks')
                    ->label('Note')
                    ->placeholder('Optional')
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->action(function (array $arguments, array $data): void {
                $channel = $this->channel($arguments);
                $user = $this->user();

                InterviewsTable::guarded('This could not be saved', fn () => app(RecruitmentActivityService::class)->log($user, [
                    'recruiter_id' => $user->employee_id,
                    'candidate_id' => $this->candidateId,
                    'candidate_application_id' => $data['candidate_application_id'] ?? $this->loggableApplications()->first()?->id,
                    'activity_type' => $channel->value,
                    'activity_datetime' => now(),
                    'outcome' => $data['outcome'] ?? null,
                    'remarks' => $data['remarks'] ?? null,
                ]));

                Notification::make()->title($channel->label().' saved in the timeline')->success()->send();
                $this->dispatch('refresh-page');
            });
    }

    /**
     * The code to call from one's own mobile, for those who do not log activities (contactMade asks the others as well).
     */
    public function scanToCallAction(): Action
    {
        return Action::make('scanToCall')
            ->visible(fn (): bool => $this->scansToCall() && filled($this->candidate()?->mobile))
            ->modalHeading(fn (): string => "Call {$this->candidate()?->full_name}")
            ->modalWidth(Width::Large)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->schema(fn (): array => $this->candidate() !== null ? [$this->callCode($this->candidate())] : []);
    }

    /**
     * The person's own details and apps, the same as in My Profile, where they are needed.
     */
    public function contactSettingsAction(): Action
    {
        return Action::make('contactSettings')
            ->visible(fn (): bool => $this->user()->employee !== null)
            ->modalHeading('My contact settings')
            ->modalDescription('Only for you, and for every candidate. Change them here or in My Profile at any time.')
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (): array => ContactDetailsFields::state($this->user()->employee))
            ->schema(fn (): array => [Grid::make(['md' => 2])->schema(ContactDetailsFields::make())])
            ->action(function (array $data): void {
                $this->user()->employee->update(Arr::only($data, ContactDetailsFields::NAMES));

                Notification::make()->title('Contact settings saved')->success()->send();
            });
    }

    public function render(): View
    {
        $candidate = $this->candidate();
        $links = [];

        foreach ($candidate === null ? [] : ActivityType::cases() as $channel) {
            $url = app(RecruiterContact::class)->url($channel, $this->user(), $candidate, $this->visibleApplications()->first(), $this->onMobile());

            if ($url === null) {
                continue;
            }

            $own = app(RecruiterContact::class)->ownAddress($this->user(), $channel);

            $links[] = [
                'channel' => $channel->value,
                'label' => $channel->label(),
                'tooltip' => $channel->label().($own !== null ? " from {$own}" : ''),
                'text' => match ($channel) {
                    ActivityType::Call => $candidate->mobile,
                    ActivityType::WhatsApp => 'WhatsApp',
                    ActivityType::Email => $candidate->email,
                },
                'icon' => match ($channel) {
                    ActivityType::Call => 'phone',
                    ActivityType::WhatsApp => 'chat-bubble-left-right',
                    ActivityType::Email => 'envelope',
                },
                // The code is in the window that opens, so there is nowhere to go.
                'url' => $channel === ActivityType::Call && $this->scansToCall() ? null : $url,
                // Webmail would otherwise open over this page, and the question with it.
                'newTab' => $channel !== ActivityType::Call && ! str_starts_with($url, 'whatsapp:'),
            ];
        }

        return view('livewire.candidate-contact', ['links' => $links, 'canLog' => $links !== [] && $this->canLog(), 'showSettings' => $this->settings && $links !== [] && $this->user()->employee !== null]);
    }

    /**
     * Whether a call starts with a code on the screen: the person's choice on a computer; on a mobile the phone dials.
     */
    private function scansToCall(): bool
    {
        return ! $this->onMobile() && app(RecruiterContact::class)->app($this->user()->employee, ActivityType::Call) === ContactApp::MobileScan;
    }

    private function onMobile(): bool
    {
        return preg_match('/Android|iPhone|iPad|iPod|Mobile/i', (string) request()->userAgent()) === 1;
    }

    private function callCode(Candidate $candidate): SchemaView
    {
        return SchemaView::make('filament.components.scan-to-call')->viewData([
            'code' => app(RecruiterContact::class)->callCode($candidate),
            'number' => $candidate->mobile,
            'url' => 'tel:'.$candidate->mobile,
        ]);
    }

    /**
     * Read through the person's own reach every time; null (nothing is shown) for a candidate outside it.
     */
    private function candidate(): ?Candidate
    {
        return $this->candidate ??= Candidate::query()->visibleTo($this->user())->find($this->candidateId);
    }

    /**
     * The one application the icons stand beside, or all of the candidate's on the candidate page, active ones first.
     *
     * @return Collection<int, CandidateApplication>
     */
    private function visibleApplications(): Collection
    {
        return $this->applications ??= CandidateApplication::query()
            ->visibleTo($this->user())
            ->where('candidate_id', $this->candidateId)
            ->when($this->applicationId !== null, fn ($query) => $query->whereKey($this->applicationId))
            ->with(['requisition.designation', 'recruiter'])
            ->orderByRaw('case when status = ? then 0 else 1 end', [ApplicationStatus::Active->value])
            ->latest('id')
            ->get();
    }

    /**
     * @return Collection<int, CandidateApplication>
     */
    private function loggableApplications(): Collection
    {
        return $this->visibleApplications()
            ->filter(fn (CandidateApplication $application): bool => app(RecruitmentActivityService::class)->mayLogFor($this->user(), $application))
            ->values();
    }

    /**
     * Whether the answer could be saved: a hiring manager, for one, may see an application they cannot log work on.
     */
    private function canLog(): bool
    {
        return $this->user()->employee !== null
            && $this->user()->can('activities.log')
            && $this->candidate() !== null
            && ($this->visibleApplications()->isEmpty() ? $this->applicationId === null : $this->loggableApplications()->isNotEmpty());
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function channel(array $arguments): ActivityType
    {
        return ActivityType::tryFrom(is_string($arguments['channel'] ?? null) ? $arguments['channel'] : '') ?? abort(404);
    }

    private function ownAddressNote(ActivityType $channel): HtmlString
    {
        $own = app(RecruiterContact::class)->ownAddress($this->user(), $channel);

        return new HtmlString($own !== null
            ? 'Use your own '.($channel === ActivityType::Email ? 'email' : 'number').': <strong>'.e($own).'</strong>'
            : 'Your '.match ($channel) {
                ActivityType::Call => 'work mobile',
                ActivityType::WhatsApp => 'WhatsApp number',
                ActivityType::Email => 'work email',
            }.' is not saved yet. <a href="'.e(Profile::getUrl()).'" target="_blank" class="underline">Add it in My Profile</a>');
    }

    private function user(): User
    {
        /** @var User $user */
        $user = auth()->user() ?? abort(403);

        return $user;
    }
}
