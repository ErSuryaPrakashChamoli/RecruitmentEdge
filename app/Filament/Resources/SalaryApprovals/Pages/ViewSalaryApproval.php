<?php

namespace App\Filament\Resources\SalaryApprovals\Pages;

use App\Filament\Concerns\GuardsDomainExceptions;
use App\Filament\Resources\Offers\Actions\SalaryApprovalActions;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\Offers\Schemas\OfferCompensationFields;
use App\Filament\Resources\Offers\Schemas\OfferSalaryFields;
use App\Filament\Resources\SalaryApprovals\SalaryApprovalResource;
use App\Filament\Resources\SalaryApprovals\Schemas\SalaryApprovalBriefing;
use App\Models\Offer;
use App\Models\OfferRevision;
use App\Models\SalaryApproval;
use App\Models\SalaryApprovalStep;
use App\Models\User;
use App\Services\MaskedResumes;
use App\Services\OfferCompensation;
use App\Services\SalaryApprovals\OfferedSalary;
use App\Services\SalaryApprovals\SalaryApprovalService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Js;
use Livewire\Attributes\Locked;

/**
 * Where an approver reads one salary and decides on it.
 */
class ViewSalaryApproval extends ViewRecord
{
    use GuardsDomainExceptions;

    protected static string $resource = SalaryApprovalResource::class;

    /**
     * The level the page showed last. A decision is on that one: somebody who approves at two levels, or who opened the page
     * before a colleague changed the salary, never agrees to figures they have not seen.
     */
    #[Locked]
    public ?int $stepId = null;

    public function getTitle(): string
    {
        return (string) static::getResource()::getRecordTitle($this->approval());
    }

    public function rendering(): void
    {
        $this->stepId = $this->approval()->currentStep()?->id;
    }

    protected function getHeaderActions(): array
    {
        $mayDecide = fn (): bool => (bool) auth()->user()?->can('decide', $this->approval());

        return [
            Action::make('approve')
                ->label('Approve')
                ->icon(Heroicon::OutlinedCheck)
                ->color('success')
                ->visible($mayDecide)
                ->modalHeading('Approve this salary')
                ->modalDescription(fn (): string => $this->summary().' '.$this->whatFollows())
                ->modalSubmitActionLabel('Approve')
                ->schema([Textarea::make('remarks')->label('Remarks')->placeholder('Optional')->rows(2)->maxLength(500)])
                ->action(fn (array $data) => $this->decide('Not approved', 'Salary approved', fn (SalaryApprovalStep $step, User $user) => app(SalaryApprovalService::class)->approve($step, $user, remarks: $data['remarks'] ?? null))),
            Action::make('changeAndApprove')
                ->label('Change and approve')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->color('warning')
                ->visible($mayDecide)
                // The pay fields work on an offer; for a revision, on the offer with the revised terms.
                ->record(fn (): Offer => $this->proposal())
                ->modalWidth(Width::FiveExtraLarge)
                ->modalHeading('Change the salary and approve it')
                ->modalDescription(fn (): string => 'The breakup is worked out again as you type. '.$this->whatFollows())
                ->modalSubmitActionLabel('Approve the changed salary')
                ->fillForm(fn (Offer $record): array => OfferRevision::termsOf($record))
                ->schema(fn (): array => [
                    // What the salary follows from and an approver leaves as it is: the service reads none of these.
                    Hidden::make('designation_id'),
                    Hidden::make('location_id'),
                    Hidden::make('expected_joining_date'),
                    Grid::make(['default' => 1, 'md' => 2])->schema(OfferCompensationFields::make(revision: $this->isRevision())),
                    Section::make('Salary breakup')
                        ->visible(OfferSalaryFields::available(...))
                        ->schema(OfferSalaryFields::make(revision: $this->isRevision())),
                    Textarea::make('remarks')->label('What you changed, and why')->helperText('The recruiter and the next level read this.')->required()->rows(2)->maxLength(500),
                ])
                ->action(fn (array $data) => $this->decide('Not approved', 'Salary changed and approved', fn (SalaryApprovalStep $step, User $user) => app(SalaryApprovalService::class)->approve($step, $user, collect($data)->only(OfferedSalary::PAY)->all(), $data['remarks']))),
            Action::make('sendBack')
                ->label('Send back')
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('danger')
                ->visible($mayDecide)
                ->modalHeading('Send this salary back')
                ->modalDescription('The recruiter can then change it and send it again. It starts at the first level once more.')
                ->modalSubmitActionLabel('Send back')
                ->schema([Textarea::make('reason')->label('What has to change')->required()->rows(3)->maxLength(500)])
                ->action(fn (array $data) => $this->decide('Not sent back', 'Salary sent back', fn (SalaryApprovalStep $step, User $user) => app(SalaryApprovalService::class)->sendBack($step, $user, $data['reason']))),
            SalaryApprovalActions::addProofs(fn (): SalaryApproval => $this->approval()),
            SalaryApprovalActions::takeBack(fn (): SalaryApproval => $this->approval())
                ->after(fn () => $this->approval()->refresh()),
            // Made on the click, as the link lasts a few minutes (SalaryApprovalBriefing::resumeUrl()).
            Action::make('openResume')
                ->label('Resume')
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('gray')
                ->visible(fn (): bool => MaskedResumes::sourcePath(SalaryApprovalBriefing::candidateOf($this->approval())) !== null)
                ->action(fn () => $this->js('window.open('.Js::from(SalaryApprovalBriefing::resumeUrl($this->approval())).", '_blank', 'noopener')")),
            Action::make('openOffer')
                ->label('Open offer')
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('gray')
                ->visible(fn (): bool => (bool) auth()->user()?->can('view', $this->approval()->offer))
                ->url(fn (): string => OfferResource::getUrl('edit', ['record' => $this->approval()->offer_id])),
        ];
    }

    /**
     * The approver's copy of the resume, with its phone numbers and email blacked out, is made now if it is not there yet,
     * so that "Resume" opens it at once a few seconds later (MaskedResumes).
     */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        if (SalaryApprovalBriefing::masksResume($this->approval())) {
            app(MaskedResumes::class)->prepare(SalaryApprovalBriefing::candidateOf($this->approval()));
        }
    }

    /**
     * @param  Closure(SalaryApprovalStep, User): SalaryApproval  $decision
     */
    private function decide(string $failed, string $done, Closure $decision): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $step = SalaryApprovalStep::query()->where('salary_approval_id', $this->approval()->id)->findOrFail($this->stepId);

        self::guarded($failed, fn () => $decision($step, $user));
        $this->approval()->refresh();
        Notification::make()->title($done)->success()->send();
    }

    private function approval(): SalaryApproval
    {
        /** @var SalaryApproval $approval */
        $approval = $this->getRecord();

        return $approval;
    }

    private function isRevision(): bool
    {
        return $this->approval()->offer_revision_id !== null;
    }

    private function proposal(): Offer
    {
        $offer = $this->approval()->offer;

        return $this->isRevision() ? (clone $offer)->forceFill(OfferRevision::termsOf($this->approval()->revision)) : $offer;
    }

    private function summary(): string
    {
        $salary = $this->approval()->current();
        $takeHome = $salary->breakup?->takeHome()['monthly'] ?? null;

        return 'CTC '.OfferCompensation::describe($salary->ctc).($takeHome !== null ? ', take-home '.OfferCompensation::money($takeHome).' a month' : '').'.';
    }

    private function whatFollows(): string
    {
        $steps = $this->approval()->steps;
        $next = $steps->firstWhere('position', ($this->approval()->currentStep()?->position ?? $steps->count()) + 1);

        return $next !== null
            ? "It then goes to level {$next->position}, {$next->name}."
            : 'You are the last level: the recruiter can then send the offer to the candidate with exactly this salary.';
    }
}
