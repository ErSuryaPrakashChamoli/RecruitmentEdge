<?php

namespace App\Filament\Support;

use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\Interviews\InterviewResource;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\RecruitmentFollowups\RecruitmentFollowupResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every action of every module, by name, for the command search (owner, 2026-12-18). Nothing is registered by hand for a
 * new module: the buttons on its list page and the actions on its rows are read from the module itself, so a module added
 * later can be searched at once. Only modules the signed-in person may open are read, and the action itself still checks
 * its own permission where it runs.
 *
 * An entry either links straight to its page, or needs a record first ("pick"): the person chooses the candidate,
 * requisition or other record, from those the action applies to.
 *
 * @phpstan-type Command array{id: string, title: string, module: string, keywords: string, icon: string, url: ?string, pick: ?string}
 */
class CommandCatalog
{
    /**
     * Modules whose rows belong to a candidate: their row actions are offered through CandidateActions, by candidate.
     *
     * @var list<class-string<resource>>
     */
    private const array CANDIDATE_MODULES = [
        CandidateResource::class,
        CandidateApplicationResource::class,
        InterviewResource::class,
        OfferResource::class,
        CandidateJoiningResource::class,
        RecruitmentFollowupResource::class,
    ];

    /**
     * Actions on the candidate rather than on one application: they open on the candidate's page.
     *
     * @var array<string, array{title: string, keywords: string, permission: string, icon: string}>
     */
    private const array PERSON_ACTIONS = [
        'applyToPosition' => ['title' => 'Apply candidate to a position', 'keywords' => 'new create application requisition put forward', 'permission' => 'candidates.create', 'icon' => 'heroicon-o-briefcase'],
        'sendMessage' => ['title' => 'Send message to candidate', 'keywords' => 'email whatsapp sms communicate template', 'permission' => 'communications.send', 'icon' => 'heroicon-o-paper-airplane'],
        'addNote' => ['title' => 'Add note about candidate', 'keywords' => 'remark comment timeline', 'permission' => 'candidates.update', 'icon' => 'heroicon-o-pencil-square'],
        'edit' => ['title' => 'Edit candidate details', 'keywords' => 'update change mobile email salary resume', 'permission' => 'candidates.update', 'icon' => 'heroicon-o-pencil'],
        'invitePortal' => ['title' => 'Invite candidate to portal', 'keywords' => 'portal access login link password', 'permission' => 'portal.manage', 'icon' => 'heroicon-o-key'],
        'editPreferences' => ['title' => 'Change communication preferences', 'keywords' => 'consent opt out unsubscribe', 'permission' => 'communications.preferences', 'icon' => 'heroicon-o-adjustments-horizontal'],
    ];

    /**
     * Names for row actions whose label depends on the row ("Activate" or "Deactivate").
     */
    private const array ROW_LABELS = [
        'toggleActive' => 'activate or deactivate',
        'archive' => 'archive or restore',
        'bonusEligibility' => 'decide referral bonus',
        'resend' => 'resend portal link',
    ];

    /**
     * Page chrome, not things a person searches for.
     */
    private const array IGNORED = ['view', 'delete', 'saveTableView', 'loadTableView', 'renameTableView', 'deleteTableView', 'why', 'askAi'];

    /**
     * @return array<string, Command>
     */
    public static function all(): array
    {
        $commands = [...self::candidateCommands(), ...self::personCommands()];

        foreach (Filament::getCurrentOrDefaultPanel()?->getResources() ?? [] as $resource) {
            if ($resource::hasPage('index') && $resource::canAccess()) {
                $commands = [...$commands, ...self::moduleCommands($resource)];
            }
        }

        foreach (Filament::getCurrentOrDefaultPanel()?->getPages() ?? [] as $page) {
            if (is_subclass_of($page, Page::class) && $page::canAccess()) {
                $commands = [...$commands, ...self::pageCommands($page)];
            }
        }

        return collect($commands)->keyBy('id')->all();
    }

    /**
     * The row actions of a module's list that apply to a record, for the second step ("which requisition?").
     *
     * @param  class-string<resource>  $resource
     */
    public static function rowAction(string $resource, string $name): ?Action
    {
        return self::table($resource)?->getFlatRecordActions()[$name] ?? null;
    }

    /**
     * Where a row action runs: the module's list with the action open on that row, or the record's edit page.
     *
     * @param  class-string<resource>  $resource
     */
    public static function rowUrl(string $resource, string $name, Model $record): string
    {
        return $name === 'edit' && $resource::hasPage('edit')
            ? $resource::getUrl('edit', ['record' => $record])
            : $resource::getUrl('index', ['tableAction' => $name, 'tableActionRecord' => $record->getKey()]);
    }

    /**
     * @return class-string<resource>|null
     */
    public static function resourceBySlug(string $slug): ?string
    {
        return Arr::first(
            Filament::getCurrentOrDefaultPanel()?->getResources() ?? [],
            fn (string $resource): bool => $resource::getSlug() === $slug && $resource::canAccess(),
        );
    }

    /**
     * @return list<Command>
     */
    private static function candidateCommands(): array
    {
        if (! CandidateActions::available()) {
            return [];
        }

        return collect(CandidateActions::all())
            ->filter(fn (array $entry): bool => (bool) auth()->user()?->can($entry['permission']))
            ->map(fn (array $entry, string $name): array => [
                'id' => "candidate:{$name}",
                'title' => $entry['title'],
                'module' => match ($entry['type']) {
                    'interview' => 'Interview',
                    'offer' => 'Offer',
                    'joining' => 'Joining',
                    'followup' => 'Follow-up',
                    default => 'Candidate',
                },
                'keywords' => $entry['keywords'].' candidate application',
                'icon' => self::icon($entry['action']),
                'url' => null,
                'pick' => 'candidate',
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<Command>
     */
    private static function personCommands(): array
    {
        if (! CandidateResource::canAccess()) {
            return [];
        }

        return collect(self::PERSON_ACTIONS)
            ->filter(fn (array $action): bool => (bool) auth()->user()?->can($action['permission']))
            ->map(fn (array $action, string $name): array => [
                'id' => "person:{$name}",
                'title' => $action['title'],
                'module' => 'Candidate',
                'keywords' => $action['keywords'],
                'icon' => $action['icon'],
                'url' => null,
                'pick' => 'person',
            ])
            ->values()
            ->all();
    }

    /**
     * The buttons of a module's list page ("New requisition", "Import from Excel") and its row actions.
     *
     * @param  class-string<resource>  $resource
     * @return list<Command>
     */
    private static function moduleCommands(string $resource): array
    {
        $module = $resource::getNavigationLabel();
        $slug = $resource::getSlug();
        $commands = [];

        foreach (self::headerActions(self::listPage($resource)) as $action) {
            $commands[] = self::command("module:{$slug}:{$action->getName()}", self::text($action), $module, $action, self::headerUrl($action, $resource::getUrl('index')));
        }

        if (in_array($resource, self::CANDIDATE_MODULES, true)) {
            return $commands;
        }

        $noun = Str::ucfirst($resource::getModelLabel());

        // Records without anything to search by are chosen on the module's own list.
        $searchable = $resource::getGloballySearchableAttributes() !== [];

        foreach (self::table($resource)?->getFlatRecordActions() ?? [] as $action) {
            if (in_array($action->getName(), self::IGNORED, true)) {
                continue;
            }

            $label = self::ROW_LABELS[$action->getName()] ?? Str::lcfirst(self::text($action));

            $commands[] = self::command("row:{$slug}:{$action->getName()}", "{$noun}: {$label}", $module, $action, $searchable ? null : $resource::getUrl('index'));
        }

        return $commands;
    }

    /**
     * @param  class-string<Page>  $page
     * @return list<Command>
     */
    private static function pageCommands(string $page): array
    {
        try {
            $url = $page::getUrl();

            return collect(self::headerActions(app($page)))
                ->map(fn (Action $action): array => self::command('page:'.$page::getSlug().":{$action->getName()}", self::text($action), $page::getNavigationLabel(), $action, self::headerUrl($action, $url)))
                ->all();
        } catch (Throwable) {
            // A page that needs something in its address has no buttons to offer from here.
            return [];
        }
    }

    /**
     * @return Command
     */
    private static function command(string $id, string $title, string $module, Action $action, ?string $url): array
    {
        return [
            'id' => $id,
            'title' => $title,
            'module' => $module,
            'keywords' => $action instanceof CreateAction ? 'new create add' : '',
            'icon' => self::icon($action),
            'url' => $url,
            'pick' => $url === null ? 'row' : null,
        ];
    }

    /**
     * The single buttons in a page's header that this person sees. Menus (saved views) are the page's own furniture.
     *
     * @return list<Action>
     */
    private static function headerActions(?Page $page): array
    {
        if ($page === null) {
            return [];
        }

        try {
            return collect((fn (): array => $this->getHeaderActions())->call($page))
                ->filter(fn (mixed $action): bool => $action instanceof Action && ! in_array($action->getName(), self::IGNORED, true))
                ->filter(fn (Action $action): bool => rescue(fn (): bool => $action->livewire($page)->isVisible(), false, report: false))
                ->values()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * A button that is a link of its own goes there; any other opens on its page.
     */
    private static function headerUrl(Action $action, string $pageUrl): string
    {
        $own = rescue(fn (): ?string => $action->getUrl(), null, report: false);

        return filled($own) ? $own : $pageUrl.(str_contains($pageUrl, '?') ? '&' : '?').http_build_query(['action' => $action->getName()]);
    }

    /**
     * @param  class-string<resource>  $resource
     */
    private static function listPage(string $resource): ?ListRecords
    {
        $page = app($resource::getPages()['index']->getPage());

        return $page instanceof ListRecords ? $page : null;
    }

    /**
     * @param  class-string<resource>  $resource
     */
    private static function table(string $resource): ?Table
    {
        $page = self::listPage($resource);

        return $page === null ? null : rescue(fn (): Table => $resource::table(Table::make($page)), null, report: false);
    }

    /**
     * The action's label; one that depends on a row falls back to its name.
     */
    private static function text(Action $action): string
    {
        $label = rescue(fn (): string|Htmlable|null => $action->getLabel(), null, report: false);

        return trim(strip_tags($label instanceof Htmlable ? $label->toHtml() : (string) $label)) ?: Str::headline((string) $action->getName());
    }

    private static function icon(Action $action): string
    {
        $icon = rescue(fn (): mixed => $action->getIcon(), null, report: false);

        return match (true) {
            is_string($icon) && str_starts_with($icon, 'heroicon-') => $icon,
            $action instanceof CreateAction => 'heroicon-o-plus',
            default => 'heroicon-o-bolt',
        };
    }
}
