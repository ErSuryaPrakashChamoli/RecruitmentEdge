<?php

namespace App\Filament\Pages;

use App\Enums\RequisitionStatus;
use App\Enums\TemplateLibraryCategory;
use App\Filament\Concerns\GuardsDomainExceptions;
use App\Filament\Resources\CandidateSources\CandidateSourceResource;
use App\Filament\Resources\CommunicationTemplates\CommunicationTemplateResource;
use App\Filament\Resources\Interviewers\InterviewerResource;
use App\Filament\Resources\JobPostings\JobPostingResource;
use App\Filament\Resources\OfferLetterTemplates\OfferLetterTemplateResource;
use App\Filament\Resources\RecruitmentPipelineTemplates\RecruitmentPipelineTemplateResource;
use App\Filament\Resources\RecruitmentRejectionReasons\RecruitmentRejectionReasonResource;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use App\Services\TemplateLibrary\TemplateLibraryService;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Ready-made templates of every kind the product uses, for an organisation that does not want to
 * start from a blank page: read one, add it with one click, and find it afterwards on the screen the
 * card names. Each kind is shown only to people whose role may create that record; everything is
 * created by TemplateLibraryService, which never duplicates or changes what exists.
 */
class TemplateLibrary extends Page
{
    use GuardsDomainExceptions;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Templates & Setup';

    protected static ?string $navigationLabel = 'Template Library';

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'Template Library';

    protected string $view = 'filament.pages.template-library';

    #[Url(as: 'category')]
    public string $activeCategory = '';

    public static function canAccess(): bool
    {
        // Automation alone is not a reason to show the library: those recipes have their own screen.
        return self::visibleCategories()->contains(fn (TemplateLibraryCategory $category): bool => $category !== TemplateLibraryCategory::Automation);
    }

    /**
     * @return Collection<int, TemplateLibraryCategory>
     */
    public static function visibleCategories(): Collection
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return collect();
        }

        return collect(TemplateLibraryCategory::cases())
            ->filter(fn (TemplateLibraryCategory $category): bool => $category === TemplateLibraryCategory::Automation
                ? AutomationTemplates::canAccess()
                : $category->canBeUsedBy($user))
            ->values();
    }

    public function category(): TemplateLibraryCategory
    {
        $categories = self::visibleCategories();
        $chosen = TemplateLibraryCategory::tryFrom($this->activeCategory);

        return $chosen !== null && $categories->contains($chosen) ? $chosen : $categories->firstOrFail();
    }

    public function showCategory(string $category): void
    {
        $this->activeCategory = $category;
    }

    /**
     * @return array{category: TemplateLibraryCategory, templates: Collection<string, array<string, mixed>>, location: string, url: string}
     */
    protected function getViewData(): array
    {
        $category = $this->category();

        return [
            'category' => $category,
            'templates' => app(TemplateLibraryService::class)->overview($category),
            'location' => self::location($category),
            'url' => self::screen($category)::getUrl(),
        ];
    }

    public function previewAction(): Action
    {
        return Action::make('preview')
            ->color('gray')
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalHeading(fn (array $arguments): string => $this->template($arguments)['name'])
            ->modalDescription(fn (array $arguments): string => $this->template($arguments)['use_when'])
            ->modalContent(fn (array $arguments) => view('filament.pages.template-library-preview', [
                'preview' => app(TemplateLibraryService::class)->preview($this->requestedCategory($arguments), (string) ($arguments['key'] ?? '')),
                'location' => self::location($this->requestedCategory($arguments)),
                'alreadyAdded' => $this->requestedCategory($arguments)->isInstallable() && ! $this->canBeAdded($arguments),
            ]))
            ->modalSubmitActionLabel('Add to workspace')
            ->modalSubmitAction(fn (Action $action, array $arguments): Action|bool => $this->canBeAdded($arguments) ? $action : false)
            ->modalCancelActionLabel('Close')
            ->action(fn (array $arguments) => $this->addTemplate($arguments));
    }

    public function addTemplateAction(): Action
    {
        return Action::make('addTemplate')
            ->action(fn (array $arguments) => $this->addTemplate($arguments));
    }

    public function addAllAction(): Action
    {
        return Action::make('addAll')
            ->requiresConfirmation()
            ->color('primary')
            ->modalIcon(Heroicon::OutlinedRectangleStack)
            ->modalHeading(fn (array $arguments): string => "Add all {$this->inSentence($this->requestedCategory($arguments))}?")
            ->modalDescription('Everything you do not have yet is added to your workspace. What you already have stays exactly as it is.')
            ->modalSubmitActionLabel('Add all')
            ->action(function (array $arguments): void {
                $category = $this->requestedCategory($arguments);
                $result = self::guarded('The templates could not be added', fn (): array => app(TemplateLibraryService::class)->addAll($this->user(), $category));

                $this->notifyAdded($category, $result['added']);

                if ($result['failed'] !== []) {
                    Notification::make()
                        ->title('Some templates could not be added')
                        ->body(collect($result['failed'])->map(fn (string $reason, string $name): string => "{$name}: {$reason}")->implode(' '))
                        ->warning()
                        ->persistent()
                        ->send();
                }
            });
    }

    /**
     * A job description becomes an advert, and an advert always belongs to a position.
     */
    public function useJobDescriptionAction(): Action
    {
        return Action::make('useJobDescription')
            ->modalWidth(Width::Large)
            ->modalHeading(fn (array $arguments): string => 'Use "'.$this->template($arguments)['name'].'" for a position')
            ->modalDescription('A draft advert is created for the position you choose. Nothing is published until you publish it.')
            ->modalSubmitActionLabel('Create draft advert')
            ->schema([
                Select::make('requisition_id')
                    ->label('Open position')
                    ->options(fn (): array => RecruitmentRequisitionResource::getEloquentQuery()
                        ->where('status', RequisitionStatus::Open)
                        ->whereDoesntHave('jobPosting')
                        ->with('designation')
                        ->get()
                        ->mapWithKeys(fn (RecruitmentRequisition $requisition): array => [$requisition->id => "{$requisition->code} · {$requisition->designation?->name}"])
                        ->all())
                    ->placeholder('Choose a position')
                    ->helperText('Only approved, Open positions without an advert are listed. Nothing here? Raise a requisition first and get it approved.')
                    ->searchable()
                    ->required(),
            ])
            ->action(function (array $arguments, array $data): void {
                $requisition = RecruitmentRequisitionResource::getEloquentQuery()->findOrFail($data['requisition_id']);
                $posting = self::guarded('The advert could not be created', fn () => app(TemplateLibraryService::class)->draftPosting($this->user(), (string) ($arguments['key'] ?? ''), $requisition));

                Notification::make()
                    ->title('Draft advert created')
                    ->body('Check the text, then publish it to your careers page.')
                    ->success()
                    ->actions([Action::make('open')->label('Open the advert')->url(JobPostingResource::getUrl('edit', ['record' => $posting]))])
                    ->send();
            });
    }

    public function downloadImportFileAction(): Action
    {
        return Action::make('downloadImportFile')
            ->action(function (array $arguments): StreamedResponse {
                $template = $this->template(['category' => TemplateLibraryCategory::ImportFiles->value, ...$arguments]);

                return response()->streamDownload(function () use ($template): void {
                    $file = fopen('php://output', 'w');
                    fputcsv($file, $template['headings'], escape: '');
                    fclose($file);
                }, $template['filename'], ['Content-Type' => 'text/csv']);
            });
    }

    /**
     * Where the records of a category live, e.g. "Templates & Setup → Message Templates". Read from
     * the screen itself, so it follows the menu.
     */
    private static function location(TemplateLibraryCategory $category): string
    {
        $group = self::screen($category)::getNavigationGroup();

        return collect([$group instanceof UnitEnum ? $group->name : $group, self::screen($category)::getNavigationLabel()])->filter()->implode(' → ');
    }

    /**
     * @return class-string<CandidateSourceResource|JobPostingResource|AutomationTemplates> a resource or page class
     */
    private static function screen(TemplateLibraryCategory $category): string
    {
        return match ($category) {
            TemplateLibraryCategory::JobDescriptions => JobPostingResource::class,
            TemplateLibraryCategory::CandidateSources => CandidateSourceResource::class,
            TemplateLibraryCategory::Pipelines => RecruitmentPipelineTemplateResource::class,
            TemplateLibraryCategory::Messages => CommunicationTemplateResource::class,
            TemplateLibraryCategory::RejectionReasons => RecruitmentRejectionReasonResource::class,
            TemplateLibraryCategory::OfferLetters => OfferLetterTemplateResource::class,
            TemplateLibraryCategory::Automation => AutomationTemplates::class,
            TemplateLibraryCategory::ImportFiles => InterviewerResource::class,
        };
    }

    /**
     * The category an action was called for. Arguments come from the browser, so one the person may
     * not use is refused here as well as in the service.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function requestedCategory(array $arguments): TemplateLibraryCategory
    {
        $category = TemplateLibraryCategory::tryFrom((string) ($arguments['category'] ?? ''));
        abort_unless($category !== null && self::visibleCategories()->contains($category), 403);

        return $category;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function template(array $arguments): array
    {
        try {
            return app(TemplateLibraryService::class)->template($this->requestedCategory($arguments), (string) ($arguments['key'] ?? ''));
        } catch (DomainException) {
            abort(404);
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function canBeAdded(array $arguments): bool
    {
        $category = $this->requestedCategory($arguments);

        return $category->isInstallable()
            && (app(TemplateLibraryService::class)->overview($category)->get((string) ($arguments['key'] ?? ''))['missing'] ?? 0) > 0;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function addTemplate(array $arguments): void
    {
        $category = $this->requestedCategory($arguments);
        $added = self::guarded('The template could not be added', fn (): int => app(TemplateLibraryService::class)->add($this->user(), $category, (string) ($arguments['key'] ?? '')));

        $this->notifyAdded($category, $added);
    }

    private function notifyAdded(TemplateLibraryCategory $category, int $added): void
    {
        $notification = $added === 0
            ? Notification::make()->title('Already in your workspace')->body('You have everything here already, so nothing was changed.')->info()
            : Notification::make()->title('Added to your workspace')->body($category === TemplateLibraryCategory::Messages
                ? 'Saved as drafts. Read each message, then set it to Active when you are ready to send it.'
                : 'You will find it in '.self::location($category).'.')->success();

        $notification
            ->actions([Action::make('open')->label('Open '.self::screen($category)::getNavigationLabel())->url(self::screen($category)::getUrl())])
            ->send();
    }

    private function inSentence(TemplateLibraryCategory $category): string
    {
        return lcfirst($category->label());
    }

    private function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }
}
