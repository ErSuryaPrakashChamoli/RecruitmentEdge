<?php

namespace App\Filament\Website;

use App\Enums\WebsitePermission;
use App\Enums\WebsiteRole;
use App\Services\Website\SiteContent;
use App\Services\Website\SiteDefaults;
use App\Services\Website\SiteIcons;
use App\Services\Website\SiteLink;
use App\Services\Website\VideoEmbed;
use App\Services\Website\WebsiteMediaLibrary;
use App\Services\Website\WebsitePostService;
use App\Services\Website\WebsiteService;
use Closure;
use DomainException;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * The website editor's forms (Platform → Website and the Website studio). Each area opens as a short step-by-step
 * form with a plain-language hint at the top; a page's sections are a builder of the section types the site renders
 * (resources/views/website/blocks). Links accept only site paths, https addresses, mailto: and tel: (SiteLink).
 */
final class WebsiteForms
{
    public static function link(string $name, string $label = 'Link', bool $required = false): TextInput
    {
        return TextInput::make($name)->label($label)->maxLength(500)->placeholder('/pricing or https://…')
            ->rule(fn (): Closure => SiteLink::rule())->required($required);
    }

    public static function icon(string $name = 'icon'): Select
    {
        return Select::make($name)->label('Icon')->options(SiteIcons::pickerOptions())->searchable()->native(false)->placeholder('No icon');
    }

    public static function hue(string $name = 'hue'): Select
    {
        return Select::make($name)->label('Colour')->options(SiteIcons::HUES)->native(false)->default('teal')->selectablePlaceholder(false);
    }

    public static function visual(string $name = 'visual', string $default = 'pipeline'): Select
    {
        return Select::make($name)->label('Illustration')->options(SiteDefaults::VISUALS)->native(false)->default($default)->selectablePlaceholder(false);
    }

    public static function hint(string $text): Callout
    {
        return Callout::make($text)->info()->columnSpanFull();
    }

    /**
     * A picture from the media library (stored as its key), with "upload a new one" right in the picker.
     */
    public static function image(string $name, string $label = 'Picture'): Select
    {
        return Select::make($name)->label($label)->native(false)->searchable()->allowHtml()->placeholder('No picture')
            ->options(fn (): array => app(WebsiteMediaLibrary::class)->options())
            ->getOptionLabelUsing(fn (mixed $value): ?string => ($media = app(WebsiteMediaLibrary::class)->find((string) $value)) ? WebsiteMediaLibrary::optionLabel($media) : null)
            ->createOptionForm(self::uploadSchema(multiple: false))
            ->createOptionModalHeading('Upload a picture')
            ->createOptionUsing(function (array $data): ?string {
                try {
                    return self::storeUploads($data)[0] ?? null;
                } catch (DomainException $e) {
                    Notification::make()->danger()->title('Not uploaded')->body($e->getMessage())->persistent()->send();

                    throw new Halt;
                }
            });
    }

    /**
     * @return list<Component|Field> the picture upload form (one or several pictures, a title and alt text)
     */
    public static function uploadSchema(bool $multiple = true): array
    {
        return [
            FileUpload::make('files')->label($multiple ? 'Pictures' : 'Picture')->required()->storeFiles(false)->multiple($multiple)->maxFiles($multiple ? 20 : 1)
                ->image()->acceptedFileTypes(array_keys(WebsiteMediaLibrary::MIMES))->maxSize(WebsiteMediaLibrary::MAX_KB)
                ->helperText('JPEG, PNG, WebP or GIF, up to 5 MB each. About 2000 pixels wide is plenty.'),
            TextInput::make('title')->label($multiple ? 'Title (blank: from the file name)' : 'Title')->maxLength(160),
            TextInput::make('alt')->label('Alt text')->maxLength(250)->helperText('Describe the picture for people using screen readers and for image search.'),
        ];
    }

    /**
     * Store the pictures from uploadSchema() in the media library.
     *
     * @param  array<string, mixed>  $data
     * @return list<string> the new keys
     *
     * @throws DomainException
     */
    public static function storeUploads(array $data): array
    {
        $keys = [];

        foreach (Arr::wrap($data['files'] ?? null) as $file) {
            if ($file instanceof TemporaryUploadedFile) {
                $keys[] = app(WebsiteMediaLibrary::class)->store((string) $file->getRealPath(), $file->getClientOriginalName(), $data['title'] ?? null, $data['alt'] ?? null, auth()->user())->key;
            }
        }

        if ($keys === []) {
            throw new DomainException('Choose a picture to upload.');
        }

        return $keys;
    }

    /**
     * A list of short lines stored as [{text}] (chips, bullets, plan features, points).
     */
    public static function lines(string $name, string $label, string $add, int $max = 8): Repeater
    {
        return self::storedAs('text', Repeater::make($name)->label($label)->simple(TextInput::make('text')->hiddenLabel()->required()->maxLength(160))
            ->addActionLabel($add)->defaultItems(0)->maxItems($max)->reorderableWithButtons());
    }

    /**
     * A one-field list whose items are stored as [{key: value}], the shape the website reads.
     */
    private static function storedAs(string $key, Repeater $list): Repeater
    {
        return $list
            ->afterStateHydrated(function (Repeater $component) use ($key): void {
                $component->rawState(array_map(fn (mixed $item): mixed => is_array($item) ? ($item[$key] ?? null) : $item, $component->getRawState() ?? []));
                $component->hydrateItems();
            })
            ->mutateDehydratedStateUsing(fn (Repeater $component, ?array $state): array => array_map(fn (mixed $value): array => [$key => $value], $component->dehydrateItems($state)));
    }

    /**
     * @return list<Step>
     */
    public static function siteSteps(): array
    {
        return [
            Step::make('Site')->schema([
                self::hint('The name and on/off switch for the whole website. Changes reach visitors after Publish.'),
                Toggle::make('enabled')->label('The public website is on')
                    ->helperText('Off: "/" opens the staff sign-in instead, and website pages are not found.'),
                TextInput::make('name')->label('Site name')->required()->maxLength(40),
                TextInput::make('tagline')->label('Tagline')->maxLength(80),
            ]),
            Step::make('Contact')->schema([
                TextInput::make('contact_email')->label('Sales e-mail')->email()->maxLength(190)->helperText('Shown in the footer and to search engines.'),
                TextInput::make('contact_phone')->label('Sales phone')->tel()->maxLength(40),
            ]),
            Step::make('Logo and icon')->schema([
                self::image('logo', 'Logo')->helperText('A wide transparent PNG or WebP, about 64 pixels tall or more. Blank: the RecruitmentEdge wordmark.'),
                self::image('logo_on_dark', 'Logo for dark backgrounds (optional)'),
                self::image('favicon', 'Browser tab icon (favicon)')->helperText('A square PNG, 512 × 512 pixels.'),
            ]),
            Step::make('Page not found')->schema([
                TextInput::make('not_found_title')->label('Heading')->maxLength(80),
                Textarea::make('not_found_text')->label('Text')->rows(2)->maxLength(240),
            ]),
        ];
    }

    /**
     * @return list<Component|Field>
     */
    public static function announcementSchema(): array
    {
        return [
            self::hint('A slim bar above the header on every page: a launch, an event or an offer.'),
            Toggle::make('enabled')->label('Show the announcement bar')->live(),
            Grid::make(['default' => 1, 'md' => 3])->schema([
                TextInput::make('badge')->label('Badge')->maxLength(16)->placeholder('New'),
                TextInput::make('text')->label('Message')->maxLength(160)->columnSpan(['md' => 2])->required(fn (Get $get): bool => (bool) $get('enabled')),
                TextInput::make('link_label')->label('Link text')->maxLength(40),
                self::link('link_url', 'Link')->columnSpan(['md' => 2]),
            ]),
        ];
    }

    /**
     * @return list<Component|Field>
     */
    public static function headerButtonsSchema(): array
    {
        return [
            self::hint('The buttons at the right of the header. "Start free trial" shows only while self-service sign-up is switched on; otherwise the main button shows.'),
            TextInput::make('sign_in_label')->label('Sign-in button text')->maxLength(30)->helperText('Opens the staff sign-in. Blank hides the button.'),
            TextInput::make('trial_label')->label('Free trial button text')->maxLength(30)->helperText('Opens self-service sign-up, when it is on. Blank hides it.'),
            TextInput::make('cta_label')->label('Main button text')->maxLength(30)->helperText('Shown when the trial button is not. Blank hides it.'),
            self::link('cta_url', 'Main button link'),
        ];
    }

    /**
     * @return list<Step>
     */
    public static function menuSteps(): array
    {
        return [
            Step::make('Menu')->schema([
                self::hint('A menu with columns opens a panel; without columns it is a plain link.'),
                TextInput::make('label')->label('Menu name')->required()->maxLength(30),
                self::link('url', 'Link (for a plain menu, and "All of …" on phones)'),
            ]),
            Step::make('Columns')->schema([
                Repeater::make('columns')->label('Columns')->hiddenLabel()
                    ->schema([
                        TextInput::make('heading')->label('Column heading')->maxLength(40)->placeholder('e.g. Plan & attract'),
                        Repeater::make('links')->label('Links')->schema([
                            Grid::make(['default' => 1, 'md' => 2])->schema([
                                TextInput::make('label')->label('Name')->required()->maxLength(40),
                                self::link('url', 'Link', true),
                                TextInput::make('description')->label('Short description')->maxLength(60)->columnSpan(['md' => 2]),
                                self::icon(),
                                self::hue(),
                                TextInput::make('badge')->label('Badge')->maxLength(12)->placeholder('e.g. New'),
                            ]),
                        ])->itemLabel(fn (array $state): ?string => $state['label'] ?? null)->collapsible()->collapsed()->cloneable()->reorderableWithButtons()
                            ->addActionLabel('Add link')->defaultItems(1)->maxItems(12),
                    ])
                    ->itemLabel(fn (array $state): string => filled($state['heading'] ?? null) ? $state['heading'] : 'Column')
                    ->collapsible()->reorderableWithButtons()->addActionLabel('Add column')->defaultItems(0)->maxItems(4),
            ]),
            Step::make('Feature card')->schema([
                Toggle::make('feature.enabled')->label('Show a feature card beside the columns')->live(),
                Grid::make(['default' => 1, 'md' => 2])->visible(fn (Get $get): bool => (bool) $get('feature.enabled'))->schema([
                    TextInput::make('feature.eyebrow')->label('Small heading')->maxLength(30),
                    TextInput::make('feature.title')->label('Title')->maxLength(70)->required(fn (Get $get): bool => (bool) $get('feature.enabled')),
                    Textarea::make('feature.text')->label('Text')->rows(2)->maxLength(200)->columnSpan(['md' => 2]),
                    TextInput::make('feature.cta_label')->label('Link text')->maxLength(40),
                    self::link('feature.cta_url', 'Link'),
                ]),
            ]),
            Step::make('Footer strip')->schema([
                TextInput::make('footer_text')->label('Text')->maxLength(80),
                TextInput::make('footer_link_label')->label('Link text')->maxLength(40),
                self::link('footer_link_url', 'Link'),
            ]),
        ];
    }

    /**
     * The page form. $editing adds "send the old address to the new one"; without $withSeo there is no "Search and
     * sharing" step (people without the SEO permission).
     *
     * @return list<Step>
     */
    public static function pageSteps(bool $editing = false, bool $withSeo = true): array
    {
        return array_values(array_filter([
            Step::make('Page')->description('Title and address')->schema(self::pageBasics($editing)),
            Step::make('Sections')->description('What the page shows, top to bottom')->schema([
                self::hint('Open a section to edit it; use the arrows to reorder. Start with a Hero: it carries the page\'s main heading.'),
                self::blocks(),
            ]),
            $withSeo ? Step::make('Search and sharing')->description('Google, LinkedIn, WhatsApp')->schema(self::pageSeoSchema()) : null,
        ]));
    }

    /**
     * @return list<Component|Field>
     */
    public static function pageBasics(bool $editing = false): array
    {
        return [
            TextInput::make('title')->label('Page title')->required()->maxLength(80),
            TextInput::make('slug')->label('Address')->prefix(url('/').'/')->maxLength(120)
                ->helperText('Lower case, like product/offers or webinar-december. Blank: the home page.')
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    try {
                        app(WebsiteService::class)->assertSlugAllowed(trim(mb_strtolower((string) $value), '/'));
                    } catch (DomainException $e) {
                        $fail($e->getMessage());
                    }
                }),
            Radio::make('status')->label('Visibility')->options(['published' => 'Visible to visitors (once published)', 'hidden' => 'Hidden: only the website team can preview it'])->default('published')->required(),
            ...($editing ? [Toggle::make('redirect_old')->label('If the address changes, send the old address to the new one (301 redirect)')->default(true)
                ->helperText('Keeps search rankings and links people saved.')] : []),
        ];
    }

    /**
     * @return list<Component|Field> a page's search and sharing fields (the page form's last step, and the SEO-only editor)
     */
    public static function pageSeoSchema(): array
    {
        return [
            Text::make(fn (Get $get): HtmlString => self::serpPreview((string) $get('seo_title'), (string) $get('title'), (string) $get('slug'), (string) $get('seo_description'))),
            TextInput::make('seo_title')->label('Title in search results')->maxLength(70)->live(debounce: 600)
                ->helperText(fn (?string $state): string => 'Blank uses the page title. '.mb_strlen((string) $state).' / 60 characters.'),
            Textarea::make('seo_description')->label('Description in search results')->rows(2)->maxLength(170)->live(debounce: 600)
                ->helperText(fn (?string $state): string => mb_strlen((string) $state).' of 120–155 characters.'),
            self::image('share_image', 'Share image')->helperText('Shown when the page is shared on LinkedIn, WhatsApp or X: 1200 × 630 pixels. Blank uses the site\'s default.'),
            TextInput::make('canonical')->label('Canonical address (advanced)')->maxLength(300)->placeholder('Blank: this page\'s own address')->rule(fn (): Closure => SiteLink::rule())
                ->helperText('Only if search engines should prefer another address.'),
            Grid::make(['default' => 1, 'md' => 2])->schema([
                Toggle::make('noindex')->label('Hide from search engines'),
                Toggle::make('hide_from_sitemap')->label('Leave out of the sitemap'),
            ]),
        ];
    }

    /**
     * A search-result preview for the page being edited.
     */
    public static function serpPreview(string $seoTitle, string $title, string $slug, string $description): HtmlString
    {
        $site = app(WebsiteService::class)->draft();
        $slug = trim(mb_strtolower($slug), '/');
        $shown = $seoTitle !== '' ? $seoTitle : ($slug === '' ? (string) ($site->section('seo')['title'] ?? $title) : $title.' · '.$site->name());
        $description = $description !== '' ? $description : (string) ($site->section('seo')['description'] ?? '');
        $host = (string) parse_url(url('/'), PHP_URL_HOST);

        return new HtmlString('<div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-white/5" aria-label="Search result preview">'
            .'<div class="text-xs text-gray-500">'.e($host.($slug !== '' ? ' › '.str_replace('/', ' › ', $slug) : '')).'</div>'
            .'<div class="mt-1 text-lg leading-snug text-[#1a0dab] dark:text-sky-300">'.e(Str::limit($shown, 62)).'</div>'
            .'<div class="mt-1 text-sm text-gray-600 dark:text-gray-400">'.e(Str::limit($description, 158)).'</div></div>');
    }

    public static function blocks(): Builder
    {
        $heading = [
            TextInput::make('eyebrow')->label('Small heading')->maxLength(40),
            TextInput::make('heading')->label('Heading')->maxLength(100),
            Textarea::make('text')->label('Introduction')->rows(2)->maxLength(300),
        ];
        $named = fn (string $label, string $field): Closure => fn (?array $state): string => $label.(filled($state[$field] ?? null) ? ' · '.$state[$field] : '');

        return Builder::make('blocks')->label('Sections')->hiddenLabel()
            ->blocks([
                Block::make('hero')->label($named('Hero', 'title'))->icon('heroicon-o-sparkles')->schema([
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        TextInput::make('eyebrow')->label('Small heading')->maxLength(60),
                        Radio::make('tone')->label('Background')->options(['ink' => 'Deep navy (dark)', 'light' => 'Light'])->default('ink')->inline(),
                        TextInput::make('title')->label('Headline')->required()->maxLength(80),
                        TextInput::make('highlight')->label('Highlighted words')->maxLength(60)->helperText('Shown on a new line in the accent colour.'),
                        Textarea::make('text')->label('Text')->rows(3)->maxLength(320)->columnSpan(['md' => 2]),
                        TextInput::make('primary_label')->label('Main button text')->maxLength(30),
                        self::link('primary_url', 'Main button link'),
                        TextInput::make('secondary_label')->label('Second button text')->maxLength(30),
                        self::link('secondary_url', 'Second button link'),
                        self::visual(),
                        self::image('image', 'Or your own picture'),
                        TextInput::make('image_alt')->label('Picture alt text')->maxLength(250)->columnSpan(['md' => 2]),
                    ]),
                    self::lines('chips', 'Proof points under the buttons', 'Add point', 4),
                ]),
                Block::make('journey')->label($named('Hiring lifecycle', 'heading'))->icon('heroicon-o-arrow-long-right')->schema([
                    ...$heading,
                    Repeater::make('items')->label('Stages, in order')->schema([
                        Grid::make(['default' => 1, 'md' => 2])->schema([
                            TextInput::make('title')->label('Stage')->required()->maxLength(60),
                            self::link('url', 'Link (optional)'),
                            Textarea::make('text')->label('Text')->rows(2)->maxLength(160)->columnSpan(['md' => 2]),
                            self::icon(),
                        ]),
                    ])->itemLabel(fn (array $state): ?string => $state['title'] ?? null)->collapsible()->collapsed()->reorderableWithButtons()->addActionLabel('Add stage')->maxItems(10),
                ]),
                Block::make('features')->label($named('Feature grid', 'heading'))->icon('heroicon-o-squares-2x2')->schema([
                    ...$heading,
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        Radio::make('columns')->label('Cards per row')->options(['2' => 'Two', '3' => 'Three', '4' => 'Four'])->default('3')->inline(),
                        Radio::make('tone')->label('Background')->options(['light' => 'Light', 'tint' => 'Tinted', 'ink' => 'Deep navy'])->default('light')->inline(),
                    ]),
                    Repeater::make('items')->label('Cards')->schema([
                        Grid::make(['default' => 1, 'md' => 2])->schema([
                            TextInput::make('title')->label('Title')->required()->maxLength(60),
                            self::link('url', 'Link (optional)'),
                            Textarea::make('text')->label('Text')->rows(2)->maxLength(240)->columnSpan(['md' => 2]),
                            self::icon(),
                            self::hue(),
                        ]),
                    ])->itemLabel(fn (array $state): ?string => $state['title'] ?? null)->collapsible()->collapsed()->cloneable()->reorderableWithButtons()->addActionLabel('Add card')->maxItems(16),
                ]),
                Block::make('spotlight')->label($named('Spotlight', 'heading'))->icon('heroicon-o-light-bulb')->schema([
                    ...$heading,
                    self::lines('bullets', 'Ticked points', 'Add point', 6),
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        self::visual(),
                        self::hue(),
                        self::image('image', 'Or your own picture'),
                        TextInput::make('image_alt')->label('Picture alt text')->maxLength(250),
                        Toggle::make('reverse')->label('Illustration on the left'),
                        TextInput::make('cta_label')->label('Link text')->maxLength(40),
                        self::link('cta_url', 'Link'),
                    ]),
                ]),
                Block::make('stats')->label('Figures')->icon('heroicon-o-chart-bar')->schema([
                    TextInput::make('heading')->label('Heading')->maxLength(80),
                    Repeater::make('items')->label('Figures')->schema([
                        Grid::make(['default' => 1, 'md' => 3])->schema([
                            TextInput::make('value')->label('Figure')->required()->maxLength(12),
                            TextInput::make('label')->label('What it counts')->maxLength(90)->columnSpan(['md' => 2]),
                        ]),
                    ])->maxItems(4)->reorderableWithButtons()->addActionLabel('Add figure')
                        ->helperText('Use only figures you can stand behind.'),
                ]),
                Block::make('steps')->label($named('Steps', 'heading'))->icon('heroicon-o-list-bullet')->schema([
                    ...$heading,
                    Repeater::make('items')->label('Steps')->schema([
                        TextInput::make('title')->label('Step')->required()->maxLength(60),
                        Textarea::make('text')->label('Text')->rows(2)->maxLength(200),
                    ])->maxItems(4)->reorderableWithButtons()->addActionLabel('Add step'),
                ]),
                Block::make('pricing')->label('Pricing plans')->icon('heroicon-o-currency-rupee')->schema([
                    ...$heading,
                    Repeater::make('plans')->label('Plans')->schema([
                        Grid::make(['default' => 1, 'md' => 3])->schema([
                            TextInput::make('name')->label('Plan')->required()->maxLength(30),
                            TextInput::make('price')->label('Price')->maxLength(20)->placeholder('₹ 999 or Custom')->helperText('Blank shows "Talk to us".'),
                            TextInput::make('period')->label('Per')->maxLength(30)->placeholder('/month'),
                            TextInput::make('note')->label('Note under the price')->maxLength(80)->columnSpan(['md' => 2]),
                            TextInput::make('badge')->label('Badge')->maxLength(20)->placeholder('Most popular'),
                            Textarea::make('description')->label('Who it is for')->rows(2)->maxLength(160)->columnSpan(['md' => 2]),
                            Toggle::make('highlighted')->label('Highlight this plan'),
                            TextInput::make('cta_label')->label('Button text')->maxLength(30),
                            self::link('cta_url', 'Button link')->columnSpan(['md' => 2]),
                        ]),
                        self::lines('features', 'What is included', 'Add line', 12),
                    ])->itemLabel(fn (array $state): ?string => $state['name'] ?? null)->collapsible()->collapsed()->cloneable()->reorderableWithButtons()->maxItems(4)->addActionLabel('Add plan')
                        ->helperText('Website only: the plans customers are billed on live in Platform → Plans.'),
                    TextInput::make('footnote')->label('Footnote')->maxLength(200),
                ]),
                Block::make('quote')->label('Quote')->icon('heroicon-o-chat-bubble-bottom-center-text')->schema([
                    Textarea::make('quote')->label('Quote')->required()->rows(3)->maxLength(400)->helperText('Only real words from a real person who agreed to be quoted.'),
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        TextInput::make('name')->label('Who said it')->maxLength(60),
                        TextInput::make('role')->label('Role and company')->maxLength(80),
                    ]),
                ]),
                Block::make('faq')->label($named('Questions and answers', 'heading'))->icon('heroicon-o-question-mark-circle')->schema([
                    TextInput::make('heading')->label('Heading')->maxLength(80),
                    Textarea::make('text')->label('Introduction')->rows(2)->maxLength(200),
                    Repeater::make('items')->label('Questions')->schema([
                        TextInput::make('question')->label('Question')->required()->maxLength(140),
                        Textarea::make('answer')->label('Answer')->required()->rows(3)->maxLength(800),
                    ])->itemLabel(fn (array $state): ?string => $state['question'] ?? null)->collapsible()->collapsed()->reorderableWithButtons()->addActionLabel('Add question')->maxItems(20),
                ]),
                Block::make('text')->label($named('Text', 'heading'))->icon('heroicon-o-document-text')->schema([
                    TextInput::make('heading')->label('Heading')->maxLength(100),
                    MarkdownEditor::make('body')->label('Text')->maxLength(12000)
                        ->toolbarButtons(['bold', 'italic', 'link', 'heading', 'bulletList', 'orderedList', 'blockquote', 'undo', 'redo']),
                ]),
                Block::make('contact')->label('Contact form')->icon('heroicon-o-envelope')->schema([
                    self::hint('Every submission lands in Website → Enquiries, with the campaign it came from.'),
                    TextInput::make('eyebrow')->label('Small heading')->maxLength(40),
                    TextInput::make('heading')->label('Heading')->required()->maxLength(100),
                    Textarea::make('text')->label('Introduction')->rows(2)->maxLength(300),
                    self::lines('points', 'Points beside the form', 'Add point', 5),
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        Radio::make('phone')->label('Phone number')->default('optional')->required()->options(['required' => 'Required', 'optional' => 'Optional', 'hidden' => 'Not asked']),
                        TextInput::make('interest')->label('Tag every enquiry from this form')->maxLength(64)->placeholder('Demo, Webinar, Partner…'),
                    ]),
                    Toggle::make('work_email_only')->label('Work e-mail only (refuse Gmail, Yahoo, Outlook and the like)')->default(true)->live(),
                    Textarea::make('blocked_domains')->label('Also refuse these domains')->rows(2)->maxLength(2000)->placeholder('example-mail.com, another.in')
                        ->visible(fn (Get $get): bool => (bool) $get('work_email_only')),
                    TextInput::make('success')->label('Thank-you message')->maxLength(160),
                ])->maxItems(1),
                Block::make('cta')->label($named('Call to action', 'heading'))->icon('heroicon-o-megaphone')->schema([
                    TextInput::make('heading')->label('Heading')->required()->maxLength(100),
                    Textarea::make('text')->label('Text')->rows(2)->maxLength(240),
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        TextInput::make('primary_label')->label('Main button text')->maxLength(30),
                        self::link('primary_url', 'Main button link'),
                        TextInput::make('secondary_label')->label('Second button text')->maxLength(30),
                        self::link('secondary_url', 'Second button link'),
                    ]),
                ]),
                Block::make('image')->label($named('Picture', 'caption'))->icon('heroicon-o-photo')->schema([
                    self::image('image')->required(),
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        TextInput::make('alt')->label('Alt text')->maxLength(250),
                        TextInput::make('caption')->label('Caption')->maxLength(200),
                        Radio::make('size')->label('Width')->options(['content' => 'Reading width', 'wide' => 'Wide', 'full' => 'Full width'])->default('wide')->inline(),
                        self::link('url', 'Link (optional)'),
                    ]),
                ]),
                Block::make('video')->label($named('Video', 'heading'))->icon('heroicon-o-play-circle')->schema([
                    ...$heading,
                    TextInput::make('url')->label('YouTube or Vimeo link')->required()->maxLength(300)->rule(fn (): Closure => VideoEmbed::rule()),
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        TextInput::make('title')->label('Video title (for screen readers)')->maxLength(120),
                        TextInput::make('caption')->label('Caption')->maxLength(200),
                    ]),
                    self::image('poster', 'Cover picture')->helperText('The video provider is contacted only when play is pressed.'),
                ]),
                Block::make('posts')->label('Latest blog posts')->icon('heroicon-o-newspaper')->schema([
                    ...$heading,
                    Grid::make(['default' => 1, 'md' => 3])->schema([
                        Radio::make('count')->label('How many')->options(['3' => 'Three', '6' => 'Six'])->default('3')->inline(),
                        Select::make('category')->label('From one category')->placeholder('All categories')->native(false)
                            ->options(fn (): array => collect(app(WebsitePostService::class)->categoryNames())->mapWithKeys(fn (string $category): array => [$category => $category])->all()),
                        Radio::make('tone')->label('Background')->options(['light' => 'Light', 'tint' => 'Tinted'])->default('light')->inline(),
                    ]),
                    TextInput::make('link_label')->label('Link to the blog')->maxLength(40)->placeholder('Read the blog'),
                ])->maxItems(2),
                Block::make('logos')->label('Customer names')->icon('heroicon-o-building-office')->schema([
                    TextInput::make('heading')->label('Heading')->maxLength(60)->placeholder('Trusted by hiring teams at'),
                    self::storedAs('name', Repeater::make('names')->label('Names')->simple(TextInput::make('name')->required()->maxLength(40))->addActionLabel('Add name')->maxItems(24)
                        ->helperText('Only customers who have agreed to be named.')),
                ]),
                Block::make('legal')->label($named('Legal document', 'title'))->icon('heroicon-o-scale')->schema([
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        TextInput::make('eyebrow')->label('Small heading')->maxLength(40),
                        TextInput::make('title')->label('Title (the page heading)')->required()->maxLength(100),
                    ]),
                    Textarea::make('intro')->label('Introduction')->rows(2)->maxLength(400),
                    DatePicker::make('updated')->label('Last updated')->required(),
                    self::lines('summary', 'At a glance', 'Add point', 8),
                    Repeater::make('sections')->label('Sections')->schema([
                        Grid::make(['default' => 1, 'md' => 2])->schema([
                            TextInput::make('heading')->label('Heading')->required()->maxLength(120),
                            TextInput::make('anchor')->label('Link name')->maxLength(60)->rule('regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'),
                        ]),
                        MarkdownEditor::make('body')->label('Text')->required()->maxLength(20000)
                            ->toolbarButtons(['bold', 'italic', 'link', 'heading', 'bulletList', 'orderedList', 'undo', 'redo'])
                            ->helperText('Use {company}, {site}, {address}, {city}, {email}, {privacy_email}, {grievance_name}, {grievance_email} or {grievance_phone}: they come from Legal details.'),
                    ])->itemLabel(fn (array $state): ?string => $state['heading'] ?? null)->collapsible()->collapsed()->reorderableWithButtons()->addActionLabel('Add section')->maxItems(40),
                ]),
            ])
            ->blockNumbers(false)->collapsible()->collapsed()->cloneable()->reorderableWithButtons()
            ->addActionLabel('Add section')->blockPickerColumns(3);
    }

    /**
     * @return list<Step>
     */
    public static function footerSteps(): array
    {
        $links = fn (string $name, string $add, int $max): Repeater => Repeater::make($name)->label('Links')->schema([
            Grid::make(['default' => 1, 'md' => 2])->schema([
                TextInput::make('label')->label('Name')->required()->maxLength(40),
                self::link('url', 'Link', true),
            ]),
        ])->itemLabel(fn (array $state): ?string => $state['label'] ?? null)->reorderableWithButtons()->addActionLabel($add)->maxItems($max)->defaultItems(0);

        return [
            Step::make('About')->schema([
                Textarea::make('blurb')->label('Short description')->rows(3)->maxLength(220),
            ]),
            Step::make('Columns')->schema([
                Repeater::make('columns')->hiddenLabel()->schema([
                    TextInput::make('heading')->label('Heading')->required()->maxLength(30),
                    $links('links', 'Add link', 10),
                ])->itemLabel(fn (array $state): ?string => $state['heading'] ?? null)->collapsible()->reorderableWithButtons()->addActionLabel('Add column')->maxItems(5),
            ]),
            Step::make('Legal and social')->schema([
                TextInput::make('legal')->label('Copyright line')->maxLength(120)->helperText('{year} becomes the current year, {company} the company in Legal details.'),
                Fieldset::make('Legal links')->schema([$links('legal_links', 'Add legal link', 6)->hiddenLabel()->columnSpanFull()]),
                Repeater::make('social')->label('Social media profiles')->schema([
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        Select::make('network')->label('Network')->options(['linkedin' => 'LinkedIn', 'x' => 'X', 'youtube' => 'YouTube', 'instagram' => 'Instagram', 'facebook' => 'Facebook'])->required()->native(false),
                        TextInput::make('url')->label('Profile address')->url()->required()->maxLength(300)->rule(fn (): Closure => SiteLink::rule()),
                    ]),
                ])->addActionLabel('Add profile')->maxItems(5)->defaultItems(0)
                    ->helperText('Shown as icons in the footer and told to search engines as the company\'s profiles.'),
            ]),
        ];
    }

    /**
     * @return list<Step>
     */
    public static function legalSteps(): array
    {
        return [
            Step::make('Company')->schema([
                self::hint('The legal pages read these facts through {tokens}. Have legal counsel approve the pages before you rely on them.'),
                TextInput::make('company')->label('Company\'s legal name')->required()->maxLength(160),
                Textarea::make('registered_office')->label('Registered office address')->rows(3)->maxLength(400),
                TextInput::make('city')->label('City (for jurisdiction)')->maxLength(60),
                TextInput::make('email')->label('E-mail for legal matters')->email()->maxLength(190),
                TextInput::make('privacy_email')->label('Privacy e-mail, if separate')->email()->maxLength(190),
            ]),
            Step::make('Grievance officer')->schema([
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('grievance_name')->label('Name')->maxLength(120),
                    TextInput::make('grievance_email')->label('E-mail')->email()->maxLength(190),
                    TextInput::make('grievance_phone')->label('Phone (optional)')->tel()->maxLength(40),
                ]),
            ]),
        ];
    }

    /**
     * @return list<Step>
     */
    public static function signInSteps(): array
    {
        return [
            Step::make('Name and logo')->schema([
                self::hint('The left side of the sign-in page, for every organisation. Each client\'s own name, logo and banner are set from the client: Tenants → the client → Sign-in page.'),
                TextInput::make('brand_name')->label('Product name')->maxLength(40)->placeholder('HumIQ')
                    ->helperText('Blank with a logo: the logo stands alone (it already shows the name).'),
                self::image('brand_logo', 'Product logo')->helperText('It sits on navy: use a light or white logo, PNG or WebP with a transparent background. Blank: the HumIQ mark.'),
            ]),
            Step::make('Words and banner')->schema([
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('headline')->label('Headline')->maxLength(60),
                    TextInput::make('highlight')->label('Highlighted words')->maxLength(60)->helperText('Follow the headline, in the accent colour.'),
                ]),
                TextInput::make('eyebrow')->label('Small heading')->maxLength(60),
                Textarea::make('text')->label('Text')->rows(2)->maxLength(240),
                self::image('banner', 'Banner picture')->helperText('Fills the left side behind the words, about 1400 × 1600 pixels. A client\'s own banner replaces it. Blank: the website\'s hero illustration.'),
            ]),
            Step::make('Notice')->schema([
                self::hint('A short notice on the staff sign-in page — planned maintenance, a new feature. Everyone who signs in sees it.'),
                Toggle::make('notice_enabled')->label('Show a notice')->live(),
                Radio::make('notice_tone')->label('Kind')->options(['info' => 'Information', 'warning' => 'Warning'])->default('info')->inline()
                    ->visible(fn (Get $get): bool => (bool) $get('notice_enabled')),
                Textarea::make('notice_text')->label('Notice')->rows(2)->maxLength(240)->required(fn (Get $get): bool => (bool) $get('notice_enabled'))
                    ->visible(fn (Get $get): bool => (bool) $get('notice_enabled')),
            ]),
            Step::make('Help link')->schema([
                TextInput::make('help_label')->label('Help link text')->maxLength(40)->placeholder('Need help signing in?'),
                TextInput::make('help_url')->label('Help link')->maxLength(300)->placeholder('https://… or mailto:…')->rule(fn (): Closure => SiteLink::rule())
                    ->helperText('Blank hides the link.'),
            ]),
        ];
    }

    /**
     * @return list<Step>
     */
    public static function seoSteps(): array
    {
        return [
            Step::make('Search results')->schema([
                self::hint('How the home page appears in Google and Bing, and what the site tells search engines about the company.'),
                TextInput::make('title')->label('Home page title in search results')->required()->maxLength(70),
                Textarea::make('description')->label('Site description')->rows(3)->maxLength(170),
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('org_name')->label('Organisation\'s name')->maxLength(120),
                    TextInput::make('lang')->label('Language of the site')->maxLength(6)->placeholder('en or en-IN')->rule('regex:/^[a-z]{2,3}(-[A-Z]{2})?$/'),
                ]),
            ]),
            Step::make('Sharing')->schema([
                self::image('share_image', 'Default share image')->helperText('1200 × 630 pixels; pages and posts can have their own. Blank uses the built-in RecruitmentEdge picture.'),
                TextInput::make('x_handle')->label('X (Twitter) account')->prefix('@')->maxLength(16)->rule('regex:/^@?[A-Za-z0-9_]{1,15}$/'),
            ]),
            Step::make('Indexing')->schema([
                Toggle::make('allow_indexing')->label('Allow search engines to list the website')
                    ->helperText(config('website.indexing', true) ? 'Off: every page says "noindex" and robots.txt closes the site.' : 'This server keeps the website out of search engines (WEBSITE_INDEXING=false), whatever this says.'),
            ]),
            Step::make('Verification')->schema([
                Text::make('Paste each tool\'s code, or its whole <meta> tag.'),
                TextInput::make('verify_google')->label('Google Search Console')->maxLength(300),
                TextInput::make('verify_bing')->label('Bing Webmaster Tools')->maxLength(300),
                TextInput::make('verify_yandex')->label('Yandex Webmaster')->maxLength(300),
                TextInput::make('verify_pinterest')->label('Pinterest')->maxLength(300),
                TextInput::make('verify_facebook')->label('Meta (Facebook) domain verification')->maxLength(300),
            ]),
        ];
    }

    /**
     * @return list<Step>
     */
    public static function marketingSteps(): array
    {
        $ids = [];

        foreach (SiteContent::TRACKERS as $key => $meta) {
            $ids[] = TextInput::make($key)->label($meta['label'])->placeholder($meta['example'])->maxLength(30)
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($key, $meta): void {
                    $value = trim((string) $value);
                    $value = $key === 'clarity_id' ? mb_strtolower($value) : mb_strtoupper($value);

                    if ($value !== '' && ! preg_match($meta['pattern'], $value)) {
                        $fail("That does not look like a {$meta['label']} identifier (e.g. {$meta['example']}).");
                    }
                });
        }

        return [
            Step::make('Analytics and ads')->schema([
                self::hint('Paste only the identifiers: the website writes the tracking code itself. Nothing loads in Preview, or before visitors accept cookies when the banner asks.'),
                Grid::make(['default' => 1, 'md' => 2])->schema($ids),
            ]),
            Step::make('Cookie banner')->description('Consent before tracking')->schema([
                Radio::make('consent')->label('Banner')->required()->default('ask')->options([
                    'ask' => 'Ask first: nothing loads until the visitor accepts (recommended)',
                    'notice' => 'Inform only: tools load straight away and the banner says so',
                    'off' => 'No banner (only if your lawyers agree)',
                ]),
                Textarea::make('consent_text')->label('Banner text')->rows(2)->maxLength(300),
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('consent_accept')->label('Accept button')->maxLength(24),
                    TextInput::make('consent_reject')->label('Decline button')->maxLength(24),
                    TextInput::make('consent_link_label')->label('Policy link text')->maxLength(40),
                    self::link('consent_link_url', 'Policy link'),
                ]),
            ]),
        ];
    }

    /**
     * @return list<Component|Field>
     */
    public static function blogSettingsSchema(): array
    {
        return [
            Toggle::make('enabled')->label('The blog is on'),
            Grid::make(['default' => 1, 'md' => 2])->schema([
                TextInput::make('base')->label('Blog address')->prefix(url('/').'/')->required()->maxLength(30)->rule('regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'),
                TextInput::make('per_page')->label('Posts per page')->numeric()->minValue(3)->maxValue(24)->default(9),
                TextInput::make('eyebrow')->label('Small heading (and breadcrumb)')->maxLength(30),
                TextInput::make('title')->label('Heading')->maxLength(80),
                Textarea::make('intro')->label('Introduction')->rows(2)->maxLength(240)->columnSpan(['md' => 2]),
                Toggle::make('show_author')->label('Show the author on posts')->default(true),
            ]),
            Fieldset::make('Call to action under every post')->schema([
                TextInput::make('cta_heading')->label('Heading')->maxLength(100)->helperText('Blank: no call to action.'),
                Textarea::make('cta_text')->label('Text')->rows(2)->maxLength(200),
                TextInput::make('cta_label')->label('Button text')->maxLength(30),
                self::link('cta_url', 'Button link'),
            ])->columns(1),
        ];
    }

    /**
     * @return list<Step>
     */
    public static function postSteps(bool $canPublish, bool $canSeo): array
    {
        return array_values(array_filter([
            Step::make('Post')->schema([
                TextInput::make('title')->label('Title')->required()->maxLength(160)->live(onBlur: true)
                    ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                        if (blank($get('slug'))) {
                            $set('slug', Str::slug((string) $state));
                        }
                    }),
                TextInput::make('slug')->label('Address')->prefix(fn (): string => url('/'.app(WebsiteService::class)->draft()->blogBase()).'/')->maxLength(120)
                    ->rule('regex:/^[a-z0-9]+(-[a-z0-9]+)*$/')->helperText('Lower-case words joined by hyphens; blank uses the title.'),
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('category')->label('Category')->maxLength(60)->datalist(fn (): array => app(WebsitePostService::class)->categoryNames())->placeholder('e.g. Interviewing'),
                    TagsInput::make('tags')->label('Tags')->splitKeys(['Tab', ','])->placeholder('Add a tag'),
                    TextInput::make('author_name')->label('Author')->maxLength(80),
                    TextInput::make('author_role')->label('Author\'s role')->maxLength(80),
                ]),
                Textarea::make('excerpt')->label('Summary')->rows(2)->maxLength(400)->helperText('Shown on the blog page and in search results.'),
            ]),
            Step::make('Article')->schema([
                MarkdownEditor::make('body')->label('Article')->hiddenLabel()->maxLength(100000)
                    ->toolbarButtons(['bold', 'italic', 'strike', 'link', 'heading', 'blockquote', 'codeBlock', 'bulletList', 'orderedList', 'table', 'undo', 'redo'])
                    ->helperText('Use ## for headings. For a picture, copy its address from Media: ![what it shows](address).'),
            ]),
            Step::make('Picture and SEO')->schema([
                self::image('cover', 'Cover picture')->helperText('1200 × 630 pixels.'),
                ...($canSeo ? [
                    TextInput::make('seo_title')->label('Title in search results')->maxLength(70)->helperText('Blank uses the post title.'),
                    Textarea::make('seo_description')->label('Description in search results')->rows(2)->maxLength(170)->helperText('Blank uses the summary.'),
                    Toggle::make('noindex')->label('Hide from search engines'),
                ] : []),
            ]),
            Step::make('Publishing')->description($canPublish ? null : 'A manager publishes it')->schema([
                Radio::make('status')->label('Status')->options(['draft' => 'Draft: only the website team can preview it', 'published' => 'Published (on the date below)'])
                    ->default('draft')->required()->disabled(! $canPublish)->dehydrated($canPublish),
                DateTimePicker::make('published_at')->label('Publish date')->seconds(false)->native(false)
                    ->helperText('Blank publishes now; a future date schedules it.')->disabled(! $canPublish)->dehydrated($canPublish),
                Toggle::make('featured')->label('Feature it first on the blog page')->disabled(! $canPublish)->dehydrated($canPublish),
            ]),
        ]));
    }

    /**
     * @return list<Component|Field>
     */
    public static function redirectSchema(): array
    {
        return [
            self::hint('Send visitors and search engines from an old address to a new one. A page at that address always wins.'),
            TextInput::make('from')->label('Old address')->required()->maxLength(300)->placeholder('/old-page')->prefix(url('/')),
            self::link('to', 'Send visitors to', true)->helperText('/pricing or a full https:// address.'),
            Radio::make('code')->label('Kind')->options(['301' => 'Permanent (301): the page has moved for good', '302' => 'Temporary (302): it will come back'])->default('301')->required(),
            TextInput::make('note')->label('Note')->maxLength(120)->placeholder('Why, for the team'),
        ];
    }

    /**
     * @return list<Component|Field>
     */
    public static function memberSchema(bool $creating): array
    {
        $roles = collect(WebsiteRole::cases())->mapWithKeys(fn (WebsiteRole $role): array => [$role->value => $role->label()])->all();

        return [
            Grid::make(['default' => 1, 'md' => 2])->schema([
                TextInput::make('name')->label('Name')->required()->maxLength(120),
                TextInput::make('email')->label('Work e-mail')->email()->required($creating)->maxLength(190)->disabled(! $creating)->dehydrated($creating)
                    ->helperText($creating ? 'A separate address: not one that signs in to an organisation or the platform.' : 'To change it, remove them and invite the new address.'),
            ]),
            Radio::make('role')->label('Role')->options($roles)->required()->live()
                ->descriptions(collect(WebsiteRole::cases())->mapWithKeys(fn (WebsiteRole $role): array => [$role->value => $role->description()])->all())
                ->afterStateUpdated(fn (?string $state, Set $set) => ($role = WebsiteRole::tryFrom((string) $state)) !== null && $role !== WebsiteRole::Custom
                    ? $set('permissions', array_map(fn (WebsitePermission $permission): string => $permission->value, $role->permissions()))
                    : null),
            CheckboxList::make('permissions')->label('Permissions')->required()->live()->columns(2)
                ->options(collect(WebsitePermission::cases())->mapWithKeys(fn (WebsitePermission $permission): array => [$permission->value => $permission->label()])->all())
                ->descriptions(collect(WebsitePermission::cases())->mapWithKeys(fn (WebsitePermission $permission): array => [$permission->value => $permission->description()])->all())
                ->afterStateUpdated(fn (?array $state, Set $set) => $set('role', WebsiteRole::matching(array_values((array) $state))->value)),
        ];
    }

    /**
     * Form state back to the stored shape: Filament keys repeater and builder items by generated ids; the site stores lists.
     *
     * @param  array<mixed>  $state
     * @return array<mixed>
     */
    public static function clean(array $state): array
    {
        $isGenerated = fn (mixed $key): bool => is_string($key) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $key) === 1;
        $cleaned = [];

        foreach ($state as $key => $value) {
            $cleaned[$key] = is_array($value) ? self::clean($value) : (is_string($value) ? trim($value) : $value);
        }

        if ($cleaned !== [] && collect(array_keys($cleaned))->every($isGenerated)) {
            return array_values($cleaned);
        }

        return $cleaned;
    }
}
