<?php

namespace App\Filament\Website\Concerns;

use App\Enums\WebsiteEnquiryStatus;
use App\Enums\WebsitePermission;
use App\Enums\WebsitePostStatus;
use App\Filament\Website\WebsiteForms;
use App\Models\User;
use App\Models\WebsiteEnquiry;
use App\Models\WebsiteMedia;
use App\Models\WebsitePost;
use App\Models\WebsiteRevision;
use App\Services\Export\ReportExportService;
use App\Services\Website\SeoChecks;
use App\Services\Website\SiteContent;
use App\Services\Website\SiteDefaults;
use App\Services\Website\WebsiteAccess;
use App\Services\Website\WebsiteEnquiryService;
use App\Services\Website\WebsiteMediaLibrary;
use App\Services\Website\WebsitePostService;
use App\Services\Website\WebsiteService;
use App\Services\Website\WebsiteTeamService;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The website editor, shared by Platform → Website (operators) and the Website studio (the website team): pages and
 * their sections, the blog, media, menus, announcement, footer, search engines, redirects, tracking and consent,
 * enquiries, site and legal details, the sign-in notice, the team and the publish history. Page-level changes are
 * edited as one shared draft; Preview shows it as visitors would see it; Publish makes it live. Blog posts have their
 * own draft → published lifecycle.
 *
 * What a person sees and may do follows their website permissions (App\Services\Website\WebsiteAccess); every
 * service re-checks them, so the page only mirrors the rules.
 */
trait EditsWebsite
{
    /**
     * The open area of the editor (see areas()).
     */
    #[Url(as: 'area')]
    public string $area = 'overview';

    #[Url(as: 'enquiries')]
    public string $enquiryFilter = 'new';

    #[Url(as: 'posts')]
    public string $postFilter = 'all';

    public string $search = '';

    /**
     * This request's permissions, asked once (Livewire keeps only public properties between requests).
     *
     * @var list<string>|null
     */
    private ?array $websitePermissions = null;

    public function mount(): void
    {
        abort_unless(WebsiteAccess::canEnter($this->websiteUser()), 403);

        if (! array_key_exists($this->area, $this->areas())) {
            $this->area = 'overview';
        }
    }

    #[Unexposed]
    public function getHeader(): ?View
    {
        return view('filament.website.empty');
    }

    #[Unexposed]
    public function websiteUser(): ?User
    {
        $user = Filament::auth()->user();

        return $user instanceof User ? $user : null;
    }

    /**
     * Whether the signed-in person holds any of these permissions.
     */
    #[Unexposed]
    public function can(WebsitePermission ...$permissions): bool
    {
        $this->websitePermissions ??= array_map(fn (WebsitePermission $permission): string => $permission->value, WebsiteAccess::permissions($this->websiteUser()));

        return array_intersect(array_map(fn (WebsitePermission $permission): string => $permission->value, $permissions), $this->websitePermissions) !== [];
    }

    /**
     * Platform operators who run the website manage the team and the sign-in notice.
     */
    #[Unexposed]
    public function managesTeam(): bool
    {
        return WebsiteAccess::managesWebsite($this->websiteUser());
    }

    #[Unexposed]
    public function inStudio(): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'studio';
    }

    /**
     * @return array<string, array{label: string, icon: string, group: string, hint: string}> the areas this person may open, in order
     */
    #[Unexposed]
    public function areas(): array
    {
        $all = [
            'overview' => ['Overview', 'heroicon-o-home', 'Start', 'What is live, what is waiting and how publishing works.', []],
            'pages' => ['Pages', 'heroicon-o-document-duplicate', 'Content', 'Every page of the site, its sections and its SEO score.', [WebsitePermission::Content, WebsitePermission::Seo]],
            'blog' => ['Blog', 'heroicon-o-newspaper', 'Content', 'Articles: drafts, scheduled and published.', [WebsitePermission::Blog, WebsitePermission::BlogPublish, WebsitePermission::Settings]],
            'media' => ['Media', 'heroicon-o-photo', 'Content', 'Pictures for pages, posts, the logo and share images.', WebsiteMediaLibrary::uploaders()],
            'header' => ['Header and menus', 'heroicon-o-bars-3-bottom-left', 'Layout', 'The menus and buttons at the top of every page.', [WebsitePermission::Content]],
            'announcement' => ['Announcement bar', 'heroicon-o-megaphone', 'Layout', 'A slim message above the header.', [WebsitePermission::Content]],
            'footer' => ['Footer and social', 'heroicon-o-bars-3', 'Layout', 'Footer links, legal links and social media profiles.', [WebsitePermission::Content]],
            'seo' => ['Search engines', 'heroicon-o-magnifying-glass', 'Marketing', 'Search titles, sharing, indexing and site verification.', [WebsitePermission::Seo]],
            'redirects' => ['Redirects', 'heroicon-o-arrows-right-left', 'Marketing', 'Send old addresses to new ones.', [WebsitePermission::Seo]],
            'marketing' => ['Tracking and consent', 'heroicon-o-chart-bar', 'Marketing', 'Analytics and ad pixels, and the cookie banner.', [WebsitePermission::Marketing]],
            'enquiries' => ['Enquiries', 'heroicon-o-inbox-arrow-down', 'Marketing', 'Leads from the contact forms, with their campaign.', [WebsitePermission::Leads]],
            'site' => ['Site and brand', 'heroicon-o-globe-alt', 'Settings', 'Name, logo, favicon, contact details, on/off.', [WebsitePermission::Settings]],
            'legal' => ['Legal details', 'heroicon-o-scale', 'Settings', 'Company facts the legal pages read.', [WebsitePermission::Settings]],
            'sign_in' => ['Sign-in page', 'heroicon-o-key', 'Settings', 'Name, logo, banner, notice and help link on the staff sign-in page.', null],
            'team' => ['Team', 'heroicon-o-user-group', 'Settings', 'Who works on the website, and what each person may do.', null],
            'history' => ['History', 'heroicon-o-clock', 'Settings', 'Earlier published versions, ready to restore.', [WebsitePermission::Publish]],
        ];
        $areas = [];

        foreach ($all as $key => [$label, $icon, $group, $hint, $needs]) {
            if ($needs === null ? $this->managesTeam() : ($needs === [] || $this->can(...$needs))) {
                $areas[$key] = ['label' => $label, 'icon' => $icon, 'group' => $group, 'hint' => $hint];
            }
        }

        return $areas;
    }

    public function open(string $area): void
    {
        if (array_key_exists($area, $this->areas())) {
            $this->area = $area;
            $this->search = '';
        }
    }

    #[Unexposed]
    public function website(): WebsiteService
    {
        return app(WebsiteService::class);
    }

    #[Unexposed]
    public function draft(): SiteContent
    {
        return $this->website()->draft();
    }

    /**
     * @return array{live: ?WebsiteRevision, draft: ?WebsiteRevision, changed: list<string>, enabled: bool}
     */
    #[Unexposed]
    public function status(): array
    {
        $website = $this->website();

        return ['live' => $website->live(), 'draft' => $website->draftRevision(), 'changed' => $website->changedAreas(), 'enabled' => $website->published()->enabled()];
    }

    #[Unexposed]
    public function areaChanged(string $area, array $changed): bool
    {
        $label = WebsiteService::AREAS[$area] ?? null;

        return $label !== null && in_array($label, $changed, true);
    }

    /**
     * @return Collection<int, WebsiteEnquiry>
     */
    #[Unexposed]
    public function enquiries(): Collection
    {
        return app(WebsiteEnquiryService::class)->list(WebsiteEnquiryStatus::tryFrom($this->enquiryFilter));
    }

    #[Unexposed]
    public function newEnquiries(): int
    {
        return $this->can(WebsitePermission::Leads) ? app(WebsiteEnquiryService::class)->newCount() : 0;
    }

    /**
     * @return Collection<int, WebsitePost>
     */
    #[Unexposed]
    public function posts(): Collection
    {
        return app(WebsitePostService::class)->forEditor($this->postFilter, $this->search !== '' ? $this->search : null);
    }

    /**
     * @return Collection<int, WebsiteMedia>
     */
    #[Unexposed]
    public function media(): Collection
    {
        return app(WebsiteMediaLibrary::class)->all($this->search !== '' ? $this->search : null);
    }

    /**
     * @return Collection<int, User>
     */
    #[Unexposed]
    public function members(): Collection
    {
        return $this->managesTeam() ? app(WebsiteTeamService::class)->members() : collect();
    }

    /**
     * @param  array<string, mixed>  $page
     * @return array{score: int, total: int, issues: list<string>}
     */
    #[Unexposed]
    public function seo(array $page): array
    {
        return SeoChecks::page($this->draft(), $page);
    }

    #[Unexposed]
    public function previewUrl(string $slug = ''): string
    {
        return route('website.preview', $slug === '' ? [] : ['slug' => $slug]);
    }

    /**
     * @param  array<string, mixed>  $page
     */
    #[Unexposed]
    public function blockSummary(array $page): string
    {
        $labels = collect((array) ($page['blocks'] ?? []))->map(fn (mixed $block): ?string => is_array($block) ? (SiteDefaults::BLOCKS[$block['type'] ?? ''] ?? null) : null)->filter()->values();

        return $labels->isEmpty() ? 'No sections yet' : $labels->countBy()->map(fn (int $count, string $label): string => $count > 1 ? "{$label} ×{$count}" : $label)->implode(' · ');
    }

    /**
     * An action ready to echo in the view with its arguments, or null when the person may not use it (a hidden action
     * would otherwise render as a disabled button).
     *
     * @param  array<string, mixed>  $arguments
     */
    #[Unexposed]
    public function rowAction(string $name, array $arguments = []): ?Action
    {
        $action = $this->getAction($name, isMounting: false);

        if (! $action instanceof Action) {
            return null;
        }

        $action = $action($arguments);

        return $action->isVisible() ? $action : null;
    }

    // ------------------------------------------------------------------ Draft and publish

    public function previewAction(): Action
    {
        return Action::make('preview')->label('Preview')->icon(Heroicon::OutlinedEye)->color('gray')
            ->url(fn (): string => $this->previewUrl(), shouldOpenInNewTab: true);
    }

    public function publishAction(): Action
    {
        return Action::make('publish')->label('Publish')->icon(Heroicon::OutlinedRocketLaunch)->color('primary')
            ->visible(fn (): bool => $this->can(WebsitePermission::Publish))
            ->disabled(fn (): bool => ! $this->website()->canPublish())
            ->tooltip(fn (): ?string => $this->website()->canPublish() ? null : 'Nothing to publish: there are no unpublished changes.')
            ->modalHeading('Publish the website')
            ->modalDescription(function (): string {
                $changed = $this->website()->changedAreas();

                return ($this->website()->live() === null ? 'This is the first publish: the site at '.url('/').' becomes the version you edit here. ' : '')
                    .($changed === [] ? 'The draft matches the live site.' : 'Changed: '.implode(', ', $changed).'.');
            })
            ->schema([Textarea::make('note')->label('What changed (for the history)')->rows(2)->maxLength(500)])
            ->modalSubmitActionLabel('Publish now')
            ->action(fn (array $data) => $this->guard(fn () => $this->website()->publish($this->websiteUser(), $data['note'] ?? null), 'The website is published', 'Visitors see the new version now.'));
    }

    public function discardAction(): Action
    {
        return Action::make('discard')->label('Discard draft')->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')
            ->visible(fn (): bool => $this->can(WebsitePermission::Publish) && $this->website()->draftRevision() !== null)
            ->requiresConfirmation()->modalHeading('Discard unpublished changes?')
            ->modalDescription('Every unpublished change is lost for good; the editor shows the live site again.')
            ->modalSubmitActionLabel('Discard changes')->modalIconColor('danger')
            ->action(fn () => $this->guard(fn () => $this->website()->discardDraft($this->websiteUser()), 'Draft discarded'));
    }

    public function restoreAction(): Action
    {
        return Action::make('restore')->label('Restore into draft')->icon(Heroicon::OutlinedArrowPath)->color('gray')->size('sm')
            ->visible(fn (): bool => $this->can(WebsitePermission::Publish))
            ->requiresConfirmation()->modalHeading('Restore this version into the draft?')
            ->modalDescription('The draft is replaced with this version. Preview it, then publish.')
            ->action(function (array $arguments): void {
                $revision = WebsiteRevision::query()->findOrFail((int) ($arguments['revision'] ?? 0));
                $this->guard(fn () => $this->website()->restore($revision, $this->websiteUser()), 'Restored into the draft', 'Preview it, then publish.');
            });
    }

    // ------------------------------------------------------------------ Areas

    public function editSiteAction(): Action
    {
        return $this->areaWizard('editSite', 'site', 'Site and brand', WebsiteForms::siteSteps(), WebsitePermission::Settings);
    }

    public function editLegalAction(): Action
    {
        return $this->areaWizard('editLegal', 'legal', 'Legal details', WebsiteForms::legalSteps(), WebsitePermission::Settings);
    }

    public function editSeoAction(): Action
    {
        return $this->areaWizard('editSeo', 'seo', 'Search engines and sharing', WebsiteForms::seoSteps(), WebsitePermission::Seo);
    }

    public function editMarketingAction(): Action
    {
        return $this->areaWizard('editMarketing', 'marketing', 'Tracking and consent', WebsiteForms::marketingSteps(), WebsitePermission::Marketing);
    }

    public function editFooterAction(): Action
    {
        return $this->areaWizard('editFooter', 'footer', 'Footer and social', WebsiteForms::footerSteps(), WebsitePermission::Content);
    }

    public function editSignInAction(): Action
    {
        return $this->areaWizard('editSignIn', 'sign_in', 'Sign-in page', WebsiteForms::signInSteps(), null);
    }

    public function editAnnouncementAction(): Action
    {
        return Action::make('editAnnouncement')->label('Edit announcement')->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (): bool => $this->can(WebsitePermission::Content))
            ->modalHeading('Announcement bar')->modalWidth(Width::ThreeExtraLarge)
            ->fillForm(fn (): array => $this->draft()->section('announcement'))
            ->schema(WebsiteForms::announcementSchema())
            ->action(fn (array $data) => $this->saveArea('announcement', $data));
    }

    public function editHeaderAction(): Action
    {
        return Action::make('editHeader')->label('Header buttons')->icon(Heroicon::OutlinedCursorArrowRays)->color('gray')
            ->visible(fn (): bool => $this->can(WebsitePermission::Content))
            ->modalHeading('Header buttons')->modalWidth(Width::TwoExtraLarge)
            ->fillForm(fn (): array => $this->draft()->section('header'))
            ->schema(WebsiteForms::headerButtonsSchema())
            ->action(fn (array $data) => $this->saveArea('header', array_intersect_key($data, array_flip(['sign_in_label', 'trial_label', 'cta_label', 'cta_url']))));
    }

    public function editBlogSettingsAction(): Action
    {
        return Action::make('editBlogSettings')->label('Blog settings')->icon(Heroicon::OutlinedCog6Tooth)->color('gray')
            ->visible(fn (): bool => $this->can(WebsitePermission::Settings))
            ->modalHeading('Blog settings')->modalWidth(Width::ThreeExtraLarge)
            ->fillForm(fn (): array => $this->draft()->blog())
            ->schema(WebsiteForms::blogSettingsSchema())
            ->action(fn (array $data) => $this->saveArea('blog', $data));
    }

    // ------------------------------------------------------------------ Menus

    public function addMenuAction(): Action
    {
        return Action::make('addMenu')->label('Add menu')->icon(Heroicon::OutlinedPlus)
            ->visible(fn (): bool => $this->can(WebsitePermission::Content))
            ->modalHeading('New menu')->slideOver()->modalWidth(Width::FourExtraLarge)
            ->fillForm(['feature' => ['enabled' => false], 'columns' => []])
            ->steps(WebsiteForms::menuSteps())
            ->action(fn (array $data) => $this->guard(fn () => $this->website()->saveMenu(null, WebsiteForms::clean($data), $this->websiteUser()), 'Menu added to the draft', self::DRAFT_NOTE));
    }

    public function editMenuAction(): Action
    {
        return Action::make('editMenu')->label('Edit')->icon(Heroicon::OutlinedPencilSquare)->size('sm')->color('gray')
            ->visible(fn (): bool => $this->can(WebsitePermission::Content))
            ->modalHeading(fn (array $arguments): string => 'Menu: '.($this->menu($arguments)['label'] ?? ''))->slideOver()->modalWidth(Width::FourExtraLarge)
            ->fillForm(fn (array $arguments): array => $this->menu($arguments) + ['feature' => ['enabled' => false]])
            ->steps(WebsiteForms::menuSteps())
            ->action(fn (array $data, array $arguments) => $this->guard(fn () => $this->website()->saveMenu((int) $arguments['index'], WebsiteForms::clean($data), $this->websiteUser()), 'Menu saved to the draft', self::DRAFT_NOTE));
    }

    public function moveMenuAction(): Action
    {
        return Action::make('moveMenu')->iconButton()->icon(fn (array $arguments): Heroicon => ($arguments['by'] ?? 1) < 0 ? Heroicon::OutlinedArrowUp : Heroicon::OutlinedArrowDown)
            ->visible(fn (): bool => $this->can(WebsitePermission::Content))
            ->label(fn (array $arguments): string => ($arguments['by'] ?? 1) < 0 ? 'Move up' : 'Move down')->color('gray')->size('sm')
            ->action(fn (array $arguments) => $this->guard(fn () => $this->website()->moveMenu((int) $arguments['index'], (int) $arguments['by'] < 0 ? -1 : 1, $this->websiteUser()), null));
    }

    public function deleteMenuAction(): Action
    {
        return Action::make('deleteMenu')->iconButton()->icon(Heroicon::OutlinedTrash)->label('Remove menu')->color('danger')->size('sm')
            ->visible(fn (): bool => $this->can(WebsitePermission::Content))
            ->requiresConfirmation()->modalHeading(fn (array $arguments): string => 'Remove the "'.($this->menu($arguments)['label'] ?? '').'" menu?')
            ->action(fn (array $arguments) => $this->guard(fn () => $this->website()->deleteMenu((int) $arguments['index'], $this->websiteUser()), 'Menu removed from the draft', self::DRAFT_NOTE));
    }

    // ------------------------------------------------------------------ Pages

    public function addPageAction(): Action
    {
        $templates = SiteDefaults::templates();

        return Action::make('addPage')->label('Add page')->icon(Heroicon::OutlinedPlus)
            ->visible(fn (): bool => $this->can(WebsitePermission::Content))
            ->modalHeading('New page')->modalDescription('Pick a starting point; you can change every section afterwards.')->modalWidth(Width::TwoExtraLarge)
            ->fillForm(['template' => 'landing', 'status' => 'hidden'])
            ->schema([
                Radio::make('template')->label('Start from')->required()
                    ->options(collect($templates)->map(fn (array $template): string => $template['label'])->all())
                    ->descriptions(collect($templates)->map(fn (array $template): string => $template['description'])->all()),
                ...WebsiteForms::pageBasics(),
            ])
            ->modalSubmitActionLabel('Create page')
            ->action(function (array $data) use ($templates): void {
                $page = ['title' => $data['title'], 'slug' => $data['slug'] ?? '', 'status' => $data['status'] ?? 'hidden', 'blocks' => $templates[$data['template']]['blocks'] ?? $templates['blank']['blocks']];
                $this->guard(fn () => $this->website()->savePage(null, $page, $this->websiteUser()), 'Page added to the draft', 'Open it with Edit to write its sections.');
            });
    }

    public function addFromLibraryAction(): Action
    {
        return Action::make('addFromLibrary')->label('Add from library')->icon(Heroicon::OutlinedSquaresPlus)->color('gray')
            ->visible(fn (): bool => $this->can(WebsitePermission::Content) && $this->website()->libraryPages() !== [])
            ->modalHeading('Add built-in pages')->modalDescription('Pages RecruitmentEdge ships with that this site does not have (removed earlier, or new).')->modalWidth(Width::TwoExtraLarge)
            ->schema(fn (): array => [
                CheckboxList::make('slugs')->label('Pages')->required()->bulkToggleable()->columns(1)
                    ->options(fn (): array => $this->website()->libraryPages())
                    ->descriptions(fn (): array => collect($this->website()->libraryPages())->mapWithKeys(fn (string $title, string $slug): array => [$slug => '/'.$slug])->all()),
            ])
            ->action(fn (array $data) => $this->guard(fn () => $this->website()->addLibraryPages((array) ($data['slugs'] ?? []), $this->websiteUser()), 'Pages added to the draft', self::DRAFT_NOTE));
    }

    public function editPageAction(): Action
    {
        return Action::make('editPage')->label('Edit')->icon(Heroicon::OutlinedPencilSquare)->size('sm')->color('gray')
            ->visible(fn (): bool => $this->can(WebsitePermission::Content))
            ->modalHeading(fn (array $arguments): string => 'Page: '.($this->page($arguments)['title'] ?? ''))->slideOver()->modalWidth(Width::FiveExtraLarge)
            ->fillForm(fn (array $arguments): array => $this->page($arguments) + ['redirect_old' => true])
            ->steps(fn (): array => $this->pageSteps(editing: true))
            ->action(function (array $data, array $arguments): void {
                $redirect = (bool) ($data['redirect_old'] ?? false);
                unset($data['redirect_old']);
                $this->guard(fn () => $this->website()->savePage((string) $arguments['slug'], WebsiteForms::clean($data), $this->websiteUser(), $redirect), 'Page saved to the draft', self::DRAFT_NOTE);
            });
    }

    /**
     * SEO-only editing of a page (its search and sharing fields), for people with the SEO permission.
     */
    public function editPageSeoAction(): Action
    {
        return Action::make('editPageSeo')->iconButton()->icon(Heroicon::OutlinedMagnifyingGlass)->label('Search and sharing')->color('gray')->size('sm')
            ->visible(fn (): bool => $this->can(WebsitePermission::Seo))
            ->modalHeading(fn (array $arguments): string => 'Search and sharing: '.($this->page($arguments)['title'] ?? ''))->modalWidth(Width::ThreeExtraLarge)
            ->fillForm(fn (array $arguments): array => $this->page($arguments))
            ->schema(WebsiteForms::pageSeoSchema())
            ->action(fn (array $data, array $arguments) => $this->guard(fn () => $this->website()->savePageSeo((string) $arguments['slug'], WebsiteForms::clean($data), $this->websiteUser()), 'Search settings saved to the draft', self::DRAFT_NOTE));
    }

    public function duplicatePageAction(): Action
    {
        return Action::make('duplicatePage')->iconButton()->icon(Heroicon::OutlinedDocumentDuplicate)->label('Duplicate')->color('gray')->size('sm')
            ->visible(fn (): bool => $this->can(WebsitePermission::Content))
            ->modalHeading('Duplicate page')->modalWidth(Width::Large)
            ->fillForm(fn (array $arguments): array => ['title' => ($this->page($arguments)['title'] ?? 'Page').' (copy)', 'slug' => trim(((string) ($arguments['slug'] ?? '') ?: 'home').'-copy', '/')])
            ->schema(fn (): array => array_slice(WebsiteForms::pageBasics(), 0, 2))
            ->action(function (array $data, array $arguments): void {
                $page = $this->page($arguments);
                $page['title'] = $data['title'];
                $page['slug'] = $data['slug'];
                $page['status'] = 'hidden';
                $this->guard(fn () => $this->website()->savePage(null, $page, $this->websiteUser()), 'Copy added to the draft as a hidden page', self::DRAFT_NOTE);
            });
    }

    public function deletePageAction(): Action
    {
        return Action::make('deletePage')->iconButton()->icon(Heroicon::OutlinedTrash)->label('Remove page')->color('danger')->size('sm')
            ->visible(fn (array $arguments): bool => $this->can(WebsitePermission::Content) && ($arguments['slug'] ?? '') !== '')
            ->modalHeading(fn (array $arguments): string => 'Remove "'.($this->page($arguments)['title'] ?? '').'"?')
            ->modalDescription('Menu and footer links to it stay; change them in Header and menus or Footer.')
            ->schema([
                TextInput::make('redirect_to')->label('Send visitors of the old address to (recommended)')->placeholder('/ or /pricing')->maxLength(300)
                    ->helperText('Blank shows "page not found".'),
            ])
            ->modalSubmitActionLabel('Remove page')->color('danger')
            ->action(fn (array $data, array $arguments) => $this->guard(fn () => $this->website()->deletePage((string) $arguments['slug'], $this->websiteUser(), $data['redirect_to'] ?? null), 'Page removed from the draft', self::DRAFT_NOTE));
    }

    // ------------------------------------------------------------------ Redirects

    public function addRedirectAction(): Action
    {
        return Action::make('addRedirect')->label('Add redirect')->icon(Heroicon::OutlinedPlus)
            ->visible(fn (): bool => $this->can(WebsitePermission::Seo))
            ->modalHeading('New redirect')->modalWidth(Width::TwoExtraLarge)
            ->schema(WebsiteForms::redirectSchema())
            ->action(fn (array $data) => $this->guard(fn () => $this->website()->saveRedirect(null, $data, $this->websiteUser()), 'Redirect added to the draft', self::DRAFT_NOTE));
    }

    public function editRedirectAction(): Action
    {
        return Action::make('editRedirect')->label('Edit')->icon(Heroicon::OutlinedPencilSquare)->size('sm')->color('gray')
            ->visible(fn (): bool => $this->can(WebsitePermission::Seo))
            ->modalHeading('Redirect')->modalWidth(Width::TwoExtraLarge)
            ->fillForm(fn (array $arguments): array => ['code' => '301'] + (array) ($this->draft()->redirects()[(int) ($arguments['index'] ?? -1)] ?? []))
            ->schema(WebsiteForms::redirectSchema())
            ->action(fn (array $data, array $arguments) => $this->guard(fn () => $this->website()->saveRedirect((int) $arguments['index'], $data, $this->websiteUser()), 'Redirect saved to the draft', self::DRAFT_NOTE));
    }

    public function deleteRedirectAction(): Action
    {
        return Action::make('deleteRedirect')->iconButton()->icon(Heroicon::OutlinedTrash)->label('Remove redirect')->color('danger')->size('sm')
            ->visible(fn (): bool => $this->can(WebsitePermission::Seo))
            ->requiresConfirmation()->modalHeading('Remove this redirect?')
            ->action(fn (array $arguments) => $this->guard(fn () => $this->website()->deleteRedirect((int) $arguments['index'], $this->websiteUser()), 'Redirect removed from the draft', self::DRAFT_NOTE));
    }

    // ------------------------------------------------------------------ Media

    public function uploadMediaAction(): Action
    {
        return Action::make('uploadMedia')->label('Upload pictures')->icon(Heroicon::OutlinedArrowUpTray)
            ->visible(fn (): bool => $this->can(...WebsiteMediaLibrary::uploaders()))
            ->modalHeading('Upload pictures')->modalWidth(Width::TwoExtraLarge)
            ->schema(WebsiteForms::uploadSchema())
            ->modalSubmitActionLabel('Upload')
            ->action(function (array $data): void {
                try {
                    $keys = WebsiteForms::storeUploads($data);
                    Notification::make()->success()->title(count($keys).' '.str('picture')->plural(count($keys)).' added to Media')->send();
                } catch (DomainException $e) {
                    Notification::make()->danger()->title('Not uploaded')->body($e->getMessage())->persistent()->send();
                }
            });
    }

    public function editMediaAction(): Action
    {
        return Action::make('editMedia')->label('Details')->icon(Heroicon::OutlinedPencilSquare)->size('sm')->color('gray')
            ->visible(fn (): bool => $this->can(...WebsiteMediaLibrary::uploaders()))
            ->modalHeading('Picture details')->modalWidth(Width::TwoExtraLarge)
            ->fillForm(fn (array $arguments): array => WebsiteMedia::query()->find((int) ($arguments['media'] ?? 0))?->only(['title', 'alt']) ?? [])
            ->schema([
                TextInput::make('title')->label('Title')->required()->maxLength(160),
                TextInput::make('alt')->label('Alt text')->maxLength(250),
            ])
            ->action(function (array $data, array $arguments): void {
                $media = WebsiteMedia::query()->findOrFail((int) $arguments['media']);
                $this->guard(fn () => app(WebsiteMediaLibrary::class)->update($media, (string) $data['title'], $data['alt'] ?? null, $this->websiteUser()), 'Picture details saved');
            });
    }

    public function deleteMediaAction(): Action
    {
        return Action::make('deleteMedia')->iconButton()->icon(Heroicon::OutlinedTrash)->label('Delete picture')->color('danger')->size('sm')
            ->visible(fn (): bool => $this->can(...WebsiteMediaLibrary::uploaders()))
            ->requiresConfirmation()->modalHeading('Delete this picture?')
            ->modalDescription('This cannot be undone. A picture still used on the site cannot be deleted.')
            ->action(function (array $arguments): void {
                $media = WebsiteMedia::query()->findOrFail((int) $arguments['media']);
                $this->guard(fn () => app(WebsiteMediaLibrary::class)->delete($media, $this->websiteUser()), 'Picture deleted');
            });
    }

    // ------------------------------------------------------------------ Blog posts

    public function addPostAction(): Action
    {
        return Action::make('addPost')->label('New post')->icon(Heroicon::OutlinedPlus)
            ->visible(fn (): bool => $this->can(WebsitePermission::Blog, WebsitePermission::BlogPublish))
            ->modalHeading('New blog post')->slideOver()->modalWidth(Width::FiveExtraLarge)
            ->fillForm(fn (): array => ['status' => 'draft', 'author_name' => $this->websiteUser()?->name])
            ->steps(fn (): array => WebsiteForms::postSteps($this->can(WebsitePermission::BlogPublish), $this->can(WebsitePermission::Seo)))
            ->action(fn (array $data) => $this->guard(fn () => app(WebsitePostService::class)->save(null, $data, $this->websiteUser()), 'Post saved'));
    }

    public function editPostAction(): Action
    {
        return Action::make('editPost')->label('Edit')->icon(Heroicon::OutlinedPencilSquare)->size('sm')->color('gray')
            ->visible(fn (array $arguments): bool => $this->canEditPost($this->post($arguments)))
            ->modalHeading(fn (array $arguments): string => 'Post: '.($this->post($arguments)?->title ?? ''))->slideOver()->modalWidth(Width::FiveExtraLarge)
            ->fillForm(fn (array $arguments): array => ($post = $this->post($arguments)) ? $post->only(['title', 'slug', 'excerpt', 'body', 'cover', 'category', 'tags', 'author_name', 'author_role', 'featured', 'seo_title', 'seo_description', 'noindex'])
                + ['status' => $post->status->value, 'published_at' => $post->published_at?->format('Y-m-d H:i')] : [])
            ->steps(fn (): array => WebsiteForms::postSteps($this->can(WebsitePermission::BlogPublish), $this->can(WebsitePermission::Seo)))
            ->action(function (array $data, array $arguments): void {
                $post = $this->post($arguments) ?? abort(404);
                $this->guard(fn () => app(WebsitePostService::class)->save($post, $data, $this->websiteUser()), 'Post saved');
            });
    }

    public function publishPostAction(): Action
    {
        $isPublished = fn (array $arguments): bool => $this->post($arguments)?->status === WebsitePostStatus::Published;

        return Action::make('publishPost')->label(fn (array $arguments): string => $isPublished($arguments) ? 'Unpublish' : 'Publish')
            ->icon(fn (array $arguments): Heroicon => $isPublished($arguments) ? Heroicon::OutlinedEyeSlash : Heroicon::OutlinedRocketLaunch)
            ->size('sm')->color('gray')
            ->visible(fn (): bool => $this->can(WebsitePermission::BlogPublish))
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => $isPublished($arguments) ? 'Take this post down?' : 'Publish this post?')
            ->modalDescription(fn (array $arguments): string => $isPublished($arguments) ? 'It leaves the blog straight away.' : 'It shows now (or on its scheduled date) while the blog is on.')
            ->action(function (array $arguments): void {
                $post = $this->post($arguments) ?? abort(404);
                $to = $post->status === WebsitePostStatus::Published ? WebsitePostStatus::Draft : WebsitePostStatus::Published;
                $this->guard(fn () => app(WebsitePostService::class)->setStatus($post, $to, $this->websiteUser()), $to === WebsitePostStatus::Published ? 'Post published' : 'Post moved back to draft');
            });
    }

    public function duplicatePostAction(): Action
    {
        return Action::make('duplicatePost')->iconButton()->icon(Heroicon::OutlinedDocumentDuplicate)->label('Duplicate')->color('gray')->size('sm')
            ->visible(fn (): bool => $this->can(WebsitePermission::Blog, WebsitePermission::BlogPublish))
            ->action(function (array $arguments): void {
                $post = $this->post($arguments) ?? abort(404);
                $this->guard(fn () => app(WebsitePostService::class)->duplicate($post, $this->websiteUser()), 'Copy saved as a draft');
            });
    }

    public function deletePostAction(): Action
    {
        return Action::make('deletePost')->iconButton()->icon(Heroicon::OutlinedTrash)->label('Delete post')->color('danger')->size('sm')
            ->visible(fn (): bool => $this->can(WebsitePermission::BlogPublish))
            ->requiresConfirmation()->modalHeading(fn (array $arguments): string => 'Delete "'.($this->post($arguments)?->title ?? '').'"?')
            ->modalDescription('Deleted for good — add a redirect if it was published.')
            ->action(function (array $arguments): void {
                $post = $this->post($arguments) ?? abort(404);
                $this->guard(fn () => app(WebsitePostService::class)->delete($post, $this->websiteUser()), 'Post deleted');
            });
    }

    public function filterPosts(string $filter): void
    {
        $this->postFilter = in_array($filter, ['all', 'draft', 'scheduled', 'published'], true) ? $filter : 'all';
    }

    // ------------------------------------------------------------------ Enquiries

    public function enquiryStatusAction(): Action
    {
        return Action::make('enquiryStatus')->label('Update')->icon(Heroicon::OutlinedCheckCircle)->color('gray')->size('sm')
            ->visible(fn (): bool => $this->can(WebsitePermission::Leads))
            ->modalHeading('Update enquiry')->modalWidth(Width::Medium)
            ->fillForm(fn (array $arguments): array => ['status' => WebsiteEnquiry::query()->find((int) ($arguments['enquiry'] ?? 0))?->status?->value ?? 'new'])
            ->schema([
                Radio::make('status')->label('Status')->options(collect(WebsiteEnquiryStatus::cases())->mapWithKeys(fn (WebsiteEnquiryStatus $status): array => [$status->value => $status->label()])->all())->required(),
                Textarea::make('note')->label('Note (optional)')->rows(2)->maxLength(300),
            ])
            ->action(function (array $data, array $arguments): void {
                $enquiry = WebsiteEnquiry::query()->findOrFail((int) $arguments['enquiry']);
                $this->guard(fn () => app(WebsiteEnquiryService::class)->setStatus($enquiry, WebsiteEnquiryStatus::from((string) $data['status']), $this->websiteUser(), $data['note'] ?? null), 'Enquiry updated');
            });
    }

    public function eraseEnquiryAction(): Action
    {
        return Action::make('eraseEnquiry')->label('Delete')->icon(Heroicon::OutlinedTrash)->color('danger')->size('sm')->iconButton()
            ->tooltip('Delete this enquiry')
            ->visible(fn (): bool => $this->can(WebsitePermission::Leads))
            ->requiresConfirmation()->modalHeading('Delete this enquiry for good?')
            ->modalDescription('This cannot be undone; only its number and the reason are kept in the audit trail.')
            ->schema([Textarea::make('reason')->label('Reason')->required()->rows(2)->maxLength(300)->placeholder('e.g. The person asked us to delete their details')])
            ->action(function (array $data, array $arguments): void {
                $enquiry = WebsiteEnquiry::query()->findOrFail((int) $arguments['enquiry']);
                $this->guard(fn () => app(WebsiteEnquiryService::class)->erase($enquiry, (string) $data['reason'], $this->websiteUser()), 'Enquiry deleted');
            });
    }

    public function exportEnquiriesAction(): Action
    {
        return Action::make('exportEnquiries')->label('Export CSV')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
            ->visible(fn (): bool => $this->can(WebsitePermission::Leads))
            ->action(function (): ?StreamedResponse {
                try {
                    $status = WebsiteEnquiryStatus::tryFrom($this->enquiryFilter);
                    $export = app(WebsiteEnquiryService::class)->export($status, $this->websiteUser());
                } catch (DomainException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return null;
                }

                return response()->streamDownload(function () use ($export): void {
                    $out = fopen('php://output', 'w');
                    fputcsv($out, $export['headers']);

                    foreach ($export['rows'] as $row) {
                        fputcsv($out, array_map(ReportExportService::neutraliseFormula(...), $row));
                    }

                    fclose($out);
                }, 'website-enquiries-'.($status?->value ?? 'all').'-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
            });
    }

    public function filterEnquiries(string $status): void
    {
        $this->enquiryFilter = in_array($status, ['new', 'contacted', 'qualified', 'closed', 'all'], true) ? $status : 'new';
    }

    // ------------------------------------------------------------------ Team (operators who manage the website)

    public function inviteMemberAction(): Action
    {
        return Action::make('inviteMember')->label('Invite member')->icon(Heroicon::OutlinedUserPlus)
            ->visible(fn (): bool => $this->managesTeam())
            ->modalHeading('Invite to the website team')
            ->modalDescription('They choose a password from the invitation and sign in at '.url('/studio').'. They never see any organisation\'s data.')
            ->modalWidth(Width::ThreeExtraLarge)
            ->fillForm(['role' => 'editor', 'permissions' => ['content', 'blog'], 'send' => 'email'])
            ->schema([
                ...WebsiteForms::memberSchema(creating: true),
                Radio::make('send')->label('Send the invitation by')->options(['email' => 'E-mail', 'link' => 'A link I copy and share'])->inline()->required(),
            ])
            ->modalSubmitActionLabel('Invite')
            ->action(function (array $data): void {
                $byLink = ($data['send'] ?? 'email') === 'link';

                try {
                    $member = app(WebsiteTeamService::class)->invite((string) $data['name'], (string) $data['email'], (array) ($data['permissions'] ?? []), $this->websiteUser(), sendEmail: ! $byLink);
                } catch (DomainException $e) {
                    Notification::make()->danger()->title($e->getMessage())->persistent()->send();

                    return;
                }

                $byLink ? $this->showInvitationLink($member) : Notification::make()->success()->title('Invitation sent')->send();
            });
    }

    public function copyInviteLinkAction(): Action
    {
        return Action::make('copyInviteLink')->label('Copy link')->icon(Heroicon::OutlinedLink)->size('sm')->color('gray')
            ->visible(fn (array $arguments): bool => $this->managesTeam() && $this->member($arguments)?->website_joined_at === null)
            ->requiresConfirmation()->modalIcon(Heroicon::OutlinedLink)
            ->modalHeading(fn (array $arguments): string => 'Invitation link for '.($this->member($arguments)?->name ?? ''))
            ->modalDescription('A new link; the earlier one stops working.')
            ->modalSubmitActionLabel('Make link')
            ->action(fn (array $arguments) => $this->showInvitationLink($this->member($arguments) ?? abort(404)));
    }

    public function invitationLinkShownAction(): Action
    {
        return Action::make('invitationLinkShown')
            ->visible(fn (): bool => $this->managesTeam())
            ->modalHeading(fn (array $arguments): string => 'Invitation link for '.($arguments['name'] ?? ''))
            ->modalWidth(Width::Large)
            ->schema(fn (array $arguments): array => [
                TextInput::make('link')->label('Share this link with '.($arguments['email'] ?? 'them'))->default((string) ($arguments['link'] ?? ''))->readOnly()->copyable(copyMessage: 'Copied')
                    ->helperText('It works for '.WebsiteTeamService::invitationHours().' hours and only once. Share it privately.'),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Done');
    }

    private function showInvitationLink(User $member): void
    {
        try {
            $link = app(WebsiteTeamService::class)->invitationLink($member, $this->websiteUser());
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return;
        }

        $this->replaceMountedAction('invitationLinkShown', ['link' => $link, 'name' => $member->name, 'email' => $member->email]);
    }

    public function editMemberAction(): Action
    {
        return Action::make('editMember')->label('Edit')->icon(Heroicon::OutlinedPencilSquare)->size('sm')->color('gray')
            ->visible(fn (): bool => $this->managesTeam())
            ->modalHeading(fn (array $arguments): string => 'Team member: '.($this->member($arguments)?->name ?? ''))->modalWidth(Width::ThreeExtraLarge)
            ->fillForm(fn (array $arguments): array => ($member = $this->member($arguments)) ? ['name' => $member->name, 'email' => $member->email, 'role' => $member->website_role, 'permissions' => (array) $member->website_permissions] : [])
            ->schema(WebsiteForms::memberSchema(creating: false))
            ->action(function (array $data, array $arguments): void {
                $member = $this->member($arguments) ?? abort(404);
                $this->guard(fn () => app(WebsiteTeamService::class)->update($member, (string) $data['name'], (array) ($data['permissions'] ?? []), $this->websiteUser()), 'Member saved');
            });
    }

    public function resendInviteAction(): Action
    {
        return Action::make('resendInvite')->label('Resend invitation')->icon(Heroicon::OutlinedEnvelope)->size('sm')->color('gray')
            ->visible(fn (array $arguments): bool => $this->managesTeam() && $this->member($arguments)?->website_joined_at === null)
            ->requiresConfirmation()->modalDescription('A new e-mail with a new link; the earlier link stops working.')
            ->action(function (array $arguments): void {
                $member = $this->member($arguments) ?? abort(404);
                $this->guard(fn () => app(WebsiteTeamService::class)->sendInvitation($member, $this->websiteUser()), 'Invitation sent again');
            });
    }

    public function suspendMemberAction(): Action
    {
        $suspended = fn (array $arguments): bool => $this->member($arguments)?->website_suspended_at !== null;

        return Action::make('suspendMember')->label(fn (array $arguments): string => $suspended($arguments) ? 'Let back in' : 'Suspend')
            ->icon(Heroicon::OutlinedNoSymbol)->size('sm')->color('gray')
            ->visible(fn (): bool => $this->managesTeam())
            ->requiresConfirmation()
            ->modalDescription(fn (array $arguments): string => $suspended($arguments) ? 'They can sign in to the studio again.' : 'They are signed out at once and cannot sign in.')
            ->schema([Textarea::make('reason')->label('Reason (optional)')->rows(2)->maxLength(300)])
            ->action(function (array $data, array $arguments): void {
                $member = $this->member($arguments) ?? abort(404);
                $suspend = $member->website_suspended_at === null;
                $this->guard(fn () => app(WebsiteTeamService::class)->setSuspended($member, $suspend, $this->websiteUser(), (string) ($data['reason'] ?? '')), $suspend ? 'Member suspended' : 'Member can sign in again');
            });
    }

    public function removeMemberAction(): Action
    {
        return Action::make('removeMember')->iconButton()->icon(Heroicon::OutlinedUserMinus)->label('Remove from team')->color('danger')->size('sm')
            ->visible(fn (): bool => $this->managesTeam())
            ->requiresConfirmation()->modalHeading(fn (array $arguments): string => 'Remove '.($this->member($arguments)?->name ?? '').' from the team?')
            ->modalDescription('They lose every website permission and are signed out. To bring them back, invite another address.')
            ->action(function (array $arguments): void {
                $member = $this->member($arguments) ?? abort(404);
                $this->guard(fn () => app(WebsiteTeamService::class)->remove($member, $this->websiteUser()), 'Removed from the team');
            });
    }

    // ------------------------------------------------------------------ Helpers

    private const string DRAFT_NOTE = 'Visitors see it after Publish. Use Preview to check it first.';

    /**
     * @return list<Step>
     */
    private function pageSteps(bool $editing = false): array
    {
        return WebsiteForms::pageSteps($editing, $this->can(WebsitePermission::Seo));
    }

    /**
     * @param  list<Step>  $steps
     */
    private function areaWizard(string $name, string $area, string $heading, array $steps, ?WebsitePermission $permission): Action
    {
        return Action::make($name)->label('Edit')->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (): bool => $permission === null ? $this->managesTeam() : $this->can($permission))
            ->modalHeading($heading)->modalWidth(Width::ThreeExtraLarge)
            ->fillForm(fn (): array => $this->draft()->section($area))
            ->steps($steps)
            ->action(fn (array $data) => $this->saveArea($area, $data));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function saveArea(string $area, array $data): void
    {
        $this->guard(fn () => $this->website()->saveArea($area, WebsiteForms::clean($data), $this->websiteUser()), (WebsiteService::AREAS[$area] ?? 'Changes').' saved to the draft', self::DRAFT_NOTE);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function menu(array $arguments): array
    {
        return (array) ($this->draft()->section('header')['menus'][(int) ($arguments['index'] ?? -1)] ?? []);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function page(array $arguments): array
    {
        return $this->draft()->page((string) ($arguments['slug'] ?? ''), includeHidden: true) ?? [];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function post(array $arguments): ?WebsitePost
    {
        return WebsitePost::query()->find((int) ($arguments['post'] ?? 0));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function member(array $arguments): ?User
    {
        $member = User::query()->find((int) ($arguments['member'] ?? 0));

        return WebsiteAccess::isMember($member) ? $member : null;
    }

    /**
     * Writers edit drafts; published and scheduled posts need "Publish blog posts".
     */
    private function canEditPost(?WebsitePost $post): bool
    {
        return $post !== null && ($this->can(WebsitePermission::BlogPublish) || ($this->can(WebsitePermission::Blog) && $post->status === WebsitePostStatus::Draft));
    }

    private function guard(callable $callback, ?string $success, ?string $body = null): void
    {
        try {
            $callback();

            if ($success !== null) {
                Notification::make()->success()->title($success)->body($body)->send();
            }
        } catch (DomainException $e) {
            Notification::make()->danger()->title('Not saved')->body($e->getMessage())->persistent()->send();
        } catch (ValidationException $e) {
            Notification::make()->danger()->title('Not saved')->body(collect($e->errors())->flatten()->first())->persistent()->send();
        }
    }
}
