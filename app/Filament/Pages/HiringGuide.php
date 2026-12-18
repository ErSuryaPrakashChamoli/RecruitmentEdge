<?php

namespace App\Filament\Pages;

use App\Filament\Support\PageGuide;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * How hiring works in RecruitmentEdge, start to finish, on one page: every step of the journey with what to do and a
 * link to where it is done. The text is PageGuide's, the same a page shows under its own title. Open to everyone who
 * can sign in; a step whose page the person may not open is shown without a link.
 */
class HiringGuide extends Page
{
    protected string $view = 'filament.pages.hiring-guide';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMap;

    protected static string|UnitEnum|null $navigationGroup = 'Overview';

    protected static ?int $navigationSort = 15;

    protected static ?string $navigationLabel = 'Hiring Guide';

    protected ?string $subheading = 'How a position goes from request to a person on board, and where each step is done.';

    public static function canAccess(): bool
    {
        return Filament::auth()->check();
    }

    /**
     * @return list<array{number: int, label: string, guide: array<string, mixed>, title: string, url: string|null}>
     */
    public function getJourney(): array
    {
        return array_map(fn (array $step, int $index): array => [
            'number' => $index + 1,
            'label' => $step['label'],
            ...$this->entry($step['page']),
        ], PageGuide::journey(), array_keys(PageGuide::journey()));
    }

    /**
     * The other pages the person can open, by chapter.
     *
     * @return array<string, list<array{guide: array<string, mixed>, title: string, url: string|null}>>
     */
    public function getChapters(): array
    {
        return collect(PageGuide::chapters())
            ->map(fn (array $pages): array => array_values(array_map(
                fn (string $page): array => $this->entry($page),
                array_filter($pages, fn (string $page): bool => $page::canAccess()),
            )))
            ->filter()
            ->all();
    }

    /**
     * @param  class-string  $page
     * @return array{guide: array<string, mixed>, title: string, url: string|null}
     */
    private function entry(string $page): array
    {
        return [
            'guide' => PageGuide::for($page) ?? ['purpose' => '', 'steps' => []],
            'title' => $page::getNavigationLabel(),
            'url' => $page::canAccess() ? $page::getUrl() : null,
        ];
    }
}
