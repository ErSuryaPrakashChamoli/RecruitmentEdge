<?php

namespace App\Filament\Support;

use App\Filament\Pages\Dashboard;
use App\Services\Tenancy\TenantCache;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * "Recent" at the end of the menu, like HumIQ's: the pages and records a person opened last, per organisation, also
 * after signing in again. Only the page and the record's id are kept. Names are read through the person's own access
 * each time, so someone who lost access sees nothing.
 */
class RecentPages
{
    private const int SHOWN = 5;

    private const int KEPT_DAYS = 30;

    /**
     * Remembers the page $route opens and returns the ones opened before it, newest first.
     *
     * @return list<array{label: string, url: string}>
     */
    public static function visit(?Route $route): array
    {
        $current = self::entry($route);
        $before = array_values(array_diff(self::entries(), [$current]));

        if ($current !== null && $current !== (self::entries()[0] ?? null)) {
            Cache::put(TenantCache::key(self::key()), array_slice([$current, ...$before], 0, self::SHOWN + 1), now()->addDays(self::KEPT_DAYS));
        }

        return array_slice(self::items($before), 0, self::SHOWN);
    }

    /**
     * What a page is remembered as: "class|record id" for a record with a name of its own, the list it belongs to for
     * any other page of a resource, or the page itself. The dashboard always leads the menu, so it is left out.
     */
    private static function entry(?Route $route): ?string
    {
        $page = $route?->getControllerClass();

        if (! is_string($page)) {
            return null;
        }

        if (is_subclass_of($page, ResourcePage::class)) {
            $resource = $page::getResource();
            $record = $route->originalParameter('record');

            return $resource::hasRecordTitle() && filled($record) ? "{$resource}|{$record}" : $resource;
        }

        return is_subclass_of($page, Page::class) && $page !== Dashboard::class && $page::shouldRegisterNavigation() ? $page : null;
    }

    /**
     * @param  list<string>  $entries
     * @return list<array{label: string, url: string}>
     */
    private static function items(array $entries): array
    {
        $panel = Filament::getCurrentOrDefaultPanel();
        $known = [...$panel->getPages(), ...$panel->getResources()];

        $entries = collect($entries)
            ->map(fn (string $entry): array => array_pad(explode('|', $entry, 2), 2, null))
            ->filter(fn (array $entry): bool => in_array($entry[0], $known, true) && $entry[0]::canAccess());

        $records = $entries->whereNotNull(1)->groupBy(0)
            ->map(fn (Collection $group, string $resource): Collection => $resource::getGlobalSearchEloquentQuery()->whereKey($group->pluck(1)->all())->get()->keyBy(fn (Model $record): string => (string) $record->getKey()));

        return $entries
            ->map(fn (array $entry): ?array => rescue(fn (): ?array => $entry[1] === null
                ? ['label' => (string) $entry[0]::getNavigationLabel(), 'url' => $entry[0]::getUrl()]
                : self::record($entry[0], $records[$entry[0]]->get($entry[1]))))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  class-string<resource>  $resource
     * @return array{label: string, url: string}|null
     */
    private static function record(string $resource, ?Model $record): ?array
    {
        if ($record === null || ! $resource::canView($record)) {
            return null;
        }

        return [
            'label' => strip_tags((string) $resource::getGlobalSearchResultTitle($record)),
            'url' => $resource::getUrl($resource::hasPage('view') ? 'view' : 'edit', ['record' => $record]),
        ];
    }

    /**
     * @return list<string>
     */
    private static function entries(): array
    {
        return array_values(array_filter((array) Cache::get(TenantCache::key(self::key()), []), is_string(...)));
    }

    private static function key(): string
    {
        return 'recent-pages:'.Filament::auth()->id();
    }
}
