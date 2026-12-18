{{--
    The website editor (App\Filament\Website\Concerns\EditsWebsite) — Platform → Website and the Website studio.
    A compact status bar (what is live, what is waiting, Publish / Preview / Discard), the areas down the left grouped
    by purpose, and the open area beside them. Every edit saves to the draft; nothing reaches visitors before Publish.
--}}
<x-filament-panels::page>
    @php
        $status = $this->status();
        $draft = $this->draft();
        $areas = $this->areas();
        $live = $status['live'];
        $changed = $status['changed'];
        $pages = $draft->pages();
        $newEnquiries = $this->newEnquiries();
        $isLive = $status['enabled'];
        $media = app(\App\Services\Website\WebsiteMediaLibrary::class);
        $groups = collect($areas)->groupBy('group', preserveKeys: true);
    @endphp

    <div class="flex flex-col gap-4">
        {{-- Status bar --}}
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-white px-4 py-3 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="flex min-w-0 items-center gap-3">
                <span class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400">
                    <x-filament::icon icon="heroicon-o-globe-alt" class="size-6" />
                </span>
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="text-lg font-semibold tracking-tight text-gray-950 dark:text-white">{{ $this->inStudio() ? 'Website studio' : 'Public website' }}</h1>
                        @if (! $isLive)
                            <x-filament::badge color="gray" size="sm">Switched off</x-filament::badge>
                        @elseif ($live === null)
                            <x-filament::badge color="info" size="sm">Live · built-in site</x-filament::badge>
                        @else
                            <x-filament::badge color="success" size="sm" icon="heroicon-m-signal">Live</x-filament::badge>
                        @endif
                        @if ($status['draft'])
                            <x-filament::badge color="warning" size="sm" icon="heroicon-m-pencil-square">Unpublished changes</x-filament::badge>
                        @endif
                    </div>
                    <p class="truncate text-sm text-gray-500 dark:text-gray-400">
                        @if ($status['draft'])
                            {{ $changed === [] ? 'The draft matches the live site.' : 'Waiting: '.implode(', ', $changed).'.' }}
                            Last edit {{ $status['draft']->updated_at?->diffForHumans() }}@if ($status['draft']->editor) by {{ $status['draft']->editor->name }}@endif.
                        @elseif ($live)
                            Published {{ $live->published_at?->diffForHumans() }}@if ($live->publisher) by {{ $live->publisher->name }}@endif. Edit any area — changes wait in a draft until you publish.
                        @else
                            Visitors see the built-in RecruitmentEdge site. Edit any area, preview, then publish to make it yours.
                        @endif
                    </p>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <a href="{{ url('/') }}" target="_blank" rel="noopener" class="inline-flex items-center gap-1 text-sm font-medium text-gray-600 hover:text-primary-600 dark:text-gray-300">
                    <x-filament::icon icon="heroicon-m-arrow-top-right-on-square" class="size-4" /> Live site
                </a>
                {{ $this->previewAction }}
                @if ($this->discardAction->isVisible()) {{ $this->discardAction }} @endif
                @if ($this->publishAction->isVisible())
                    {{ $this->publishAction }}
                @else
                    <span class="text-xs text-gray-500 dark:text-gray-400">A website manager publishes your changes.</span>
                @endif
            </div>
        </div>

        <div class="grid items-start gap-4 lg:grid-cols-[15rem_minmax(0,1fr)]">
            {{-- Areas --}}
            <nav aria-label="Website areas" class="flex gap-1 overflow-x-auto rounded-xl bg-white p-2 shadow-sm ring-1 ring-gray-950/5 lg:sticky lg:top-20 lg:flex-col lg:overflow-visible dark:bg-gray-900 dark:ring-white/10">
                @foreach ($groups as $group => $items)
                    <p class="hidden px-2 pt-2 pb-1 text-[11px] font-semibold uppercase tracking-wider text-gray-400 lg:block">{{ $group }}</p>
                    @foreach ($items as $key => $meta)
                        <button type="button" wire:click="open('{{ $key }}')" @class([
                            'flex shrink-0 items-center gap-2 rounded-lg px-2.5 py-2 text-left text-sm font-medium transition',
                            'bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-primary-300' => $area === $key,
                            'text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5' => $area !== $key,
                        ]) aria-current="{{ $area === $key ? 'page' : 'false' }}">
                            <x-filament::icon :icon="$meta['icon']" class="size-5 shrink-0" />
                            <span class="whitespace-nowrap">{{ $meta['label'] }}</span>
                            @if ($this->areaChanged($key, $changed))
                                <span class="size-2 rounded-full bg-warning-500" title="Unpublished changes"><span class="sr-only">(unpublished changes)</span></span>
                            @endif
                            @if ($key === 'enquiries' && $newEnquiries > 0)
                                <x-filament::badge color="warning" size="sm" class="ms-auto">{{ $newEnquiries }}</x-filament::badge>
                            @endif
                        </button>
                    @endforeach
                @endforeach
            </nav>

            {{-- The open area --}}
            <section aria-labelledby="website-area-title" class="min-w-0 rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <header class="flex flex-wrap items-start justify-between gap-3 border-b border-gray-100 px-4 py-3 dark:border-white/10">
                    <div class="min-w-0">
                        <h2 id="website-area-title" class="text-base font-semibold text-gray-950 dark:text-white">{{ $areas[$area]['label'] }}</h2>
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ $areas[$area]['hint'] }}</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        @switch($area)
                            @case('pages') {{ $this->rowAction('addFromLibrary') }} {{ $this->rowAction('addPage') }} @break
                            @case('blog') {{ $this->rowAction('editBlogSettings') }} {{ $this->rowAction('addPost') }} @break
                            @case('media') {{ $this->rowAction('uploadMedia') }} @break
                            @case('header') {{ $this->rowAction('editHeader') }} {{ $this->rowAction('addMenu') }} @break
                            @case('announcement') {{ $this->rowAction('editAnnouncement') }} @break
                            @case('footer') {{ $this->rowAction('editFooter') }} @break
                            @case('sign_in') {{ $this->rowAction('editSignIn') }} @break
                            @case('site') {{ $this->rowAction('editSite') }} @break
                            @case('legal') {{ $this->rowAction('editLegal') }} @break
                            @case('seo') {{ $this->rowAction('editSeo') }} @break
                            @case('redirects') {{ $this->rowAction('addRedirect') }} @break
                            @case('marketing') {{ $this->rowAction('editMarketing') }} @break
                            @case('enquiries') {{ $this->rowAction('exportEnquiries') }} @break
                            @case('team') {{ $this->rowAction('inviteMember') }} @break
                        @endswitch
                    </div>
                </header>

                <div class="p-4">
                    @if ($area === 'overview')
                        <ol class="grid gap-3 md:grid-cols-3">
                            @foreach ([['1', 'Edit', 'Open an area on the left. Every change is saved to a shared draft — visitors do not see it yet.', 'heroicon-o-pencil-square'], ['2', 'Preview', 'Press Preview to see the draft exactly as visitors will, on any page.', 'heroicon-o-eye'], ['3', 'Publish', $this->can(\App\Enums\WebsitePermission::Publish) ? 'Press Publish. Every published version is kept in History and can be restored.' : 'A website manager reviews and publishes your changes.', 'heroicon-o-rocket-launch']] as [$n, $title, $text, $icon])
                                <li class="flex gap-3 rounded-lg bg-gray-50 p-3 dark:bg-white/5">
                                    <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary-600 text-sm font-semibold text-white">{{ $n }}</span>
                                    <div><p class="text-sm font-semibold text-gray-950 dark:text-white">{{ $title }}</p><p class="text-sm text-gray-600 dark:text-gray-400">{{ $text }}</p></div>
                                </li>
                            @endforeach
                        </ol>

                        @php
                            $weak = collect($pages)->map(fn ($p) => $this->seo($p))->filter(fn ($c) => $c['score'] < $c['total'])->count();
                            $cards = array_filter([
                                isset($areas['pages']) ? ['pages', 'Pages', count($pages), $weak === 0 ? 'Every page passes the SEO checks' : $weak.' with SEO suggestions', 'heroicon-o-document-duplicate'] : null,
                                isset($areas['blog']) ? ['blog', 'Blog posts', \App\Models\WebsitePost::query()->visible()->count(), \App\Models\WebsitePost::query()->where('status', 'draft')->count().' drafts · blog '.($draft->blogEnabled() ? 'on' : 'off'), 'heroicon-o-newspaper'] : null,
                                isset($areas['enquiries']) ? ['enquiries', 'New enquiries', $newEnquiries, 'From the contact forms', 'heroicon-o-inbox-arrow-down'] : null,
                                isset($areas['marketing']) ? ['marketing', 'Tracking tools', count($draft->trackers()), 'Cookie banner: '.['ask' => 'asks first', 'notice' => 'informs', 'off' => 'off'][$draft->consentMode()], 'heroicon-o-chart-bar'] : null,
                                isset($areas['seo']) ? ['seo', 'Search engines', $draft->allowsIndexing() ? 'Open' : 'Closed', $draft->allowsIndexing() ? 'Published pages may be listed' : 'Every page says noindex', 'heroicon-o-magnifying-glass'] : null,
                                isset($areas['team']) ? ['team', 'Website team', $this->members()->count(), 'Marketing, SEO and content people', 'heroicon-o-user-group'] : null,
                            ]);
                        @endphp
                        <div class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                            @foreach ($cards as [$key, $label, $value, $meta, $icon])
                                <button type="button" wire:click="open('{{ $key }}')" class="flex items-center gap-3 rounded-lg p-3 text-left ring-1 ring-gray-950/5 transition hover:ring-primary-500 dark:ring-white/10">
                                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400"><x-filament::icon :icon="$icon" class="size-5" /></span>
                                    <span class="min-w-0">
                                        <span class="block text-xs font-medium text-gray-500 dark:text-gray-400">{{ $label }}</span>
                                        <span class="block text-lg font-semibold text-gray-950 dark:text-white">{{ $value }}</span>
                                        <span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ $meta }}</span>
                                    </span>
                                </button>
                            @endforeach
                        </div>

                        @if ($this->inStudio() || ! $this->managesTeam())
                            <p class="mt-4 text-sm text-gray-600 dark:text-gray-400">
                                <span class="font-medium text-gray-950 dark:text-white">You can:</span>
                                {{ collect(\App\Services\Website\WebsiteAccess::permissions($this->websiteUser()))->map(fn ($p) => $p->label())->implode(' · ') }}
                            </p>
                        @endif

                    @elseif ($area === 'pages')
                        <ul role="list" class="divide-y divide-gray-100 dark:divide-white/10">
                            @foreach ($pages as $page)
                                @php($slug = trim((string) ($page['slug'] ?? ''), '/'))
                                @php($check = $this->seo($page))
                                <li class="flex flex-wrap items-start gap-3 py-3" wire:key="page-{{ $slug ?: 'home' }}">
                                    <div class="min-w-0 flex-1">
                                        <p class="flex flex-wrap items-center gap-2 text-sm font-semibold text-gray-950 dark:text-white">
                                            {{ $page['title'] ?? 'Untitled' }}
                                            @if ($slug === '')<x-filament::badge color="primary" size="sm">Home</x-filament::badge>@endif
                                            @if (($page['status'] ?? 'published') === 'hidden')<x-filament::badge color="gray" size="sm">Hidden</x-filament::badge>@endif
                                            <x-filament::badge size="sm" :color="$check['score'] === $check['total'] ? 'success' : ($check['score'] >= $check['total'] - 1 ? 'warning' : 'danger')">SEO {{ $check['score'] }}/{{ $check['total'] }}</x-filament::badge>
                                        </p>
                                        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400"><span class="font-mono">/{{ $slug }}</span> · {{ $this->blockSummary($page) }}</p>
                                        @if ($check['issues'] !== [])
                                            <details class="mt-1 text-xs text-gray-600 dark:text-gray-400">
                                                <summary class="cursor-pointer select-none text-primary-600 dark:text-primary-400">{{ count($check['issues']) }} SEO {{ str('suggestion')->plural(count($check['issues'])) }}</summary>
                                                <ul class="mt-1 list-disc ps-5">@foreach ($check['issues'] as $issue)<li>{{ $issue }}</li>@endforeach</ul>
                                            </details>
                                        @endif
                                    </div>
                                    <div class="flex shrink-0 items-center gap-1">
                                        <a href="{{ $this->previewUrl($slug) }}" target="_blank" rel="noopener" class="rounded-md p-1.5 text-gray-400 hover:bg-gray-50 hover:text-primary-600 dark:hover:bg-white/5" title="Preview /{{ $slug }}">
                                            <x-filament::icon icon="heroicon-m-arrow-top-right-on-square" class="size-4" /><span class="sr-only">Preview {{ $page['title'] ?? '' }}</span>
                                        </a>
                                        {{ $this->rowAction('editPage', ['slug' => $slug]) }}
                                        {{ $this->rowAction('editPageSeo', ['slug' => $slug]) }}
                                        {{ $this->rowAction('duplicatePage', ['slug' => $slug]) }}
                                        {{ $this->rowAction('deletePage', ['slug' => $slug]) }}
                                    </div>
                                </li>
                            @endforeach
                        </ul>

                    @elseif ($area === 'blog')
                        <div class="mb-3 flex flex-wrap items-center gap-2">
                            @foreach (['all' => 'All', 'draft' => 'Drafts', 'scheduled' => 'Scheduled', 'published' => 'Published'] as $key => $label)
                                <x-filament::button size="xs" :color="$postFilter === $key ? 'primary' : 'gray'" :outlined="$postFilter !== $key" wire:click="filterPosts('{{ $key }}')">{{ $label }}</x-filament::button>
                            @endforeach
                            <x-filament::input.wrapper class="ms-auto w-full sm:w-64" prefix-icon="heroicon-m-magnifying-glass">
                                <x-filament::input type="search" wire:model.live.debounce.400ms="search" placeholder="Search posts" aria-label="Search posts" />
                            </x-filament::input.wrapper>
                        </div>
                        <p class="mb-2 text-xs text-gray-500 dark:text-gray-400">
                            The blog is {{ $draft->blogEnabled() ? 'on' : 'off' }} at <span class="font-mono">/{{ $draft->blogBase() }}</span>.
                            {{ $this->can(\App\Enums\WebsitePermission::BlogPublish) ? 'Posts go live when you publish them — no site-wide Publish needed.' : 'A manager publishes your drafts.' }}
                        </p>
                        @php($posts = $this->posts())
                        @if ($posts->isEmpty())
                            <x-filament::empty-state icon="heroicon-o-newspaper" heading="No posts here yet" description="Write the first article with New post." />
                        @else
                            <ul role="list" class="divide-y divide-gray-100 dark:divide-white/10">
                                @foreach ($posts as $post)
                                    <li class="flex flex-wrap items-center gap-3 py-3" wire:key="post-{{ $post->id }}">
                                        @if ($cover = $media->find($post->cover))
                                            <img src="{{ $cover->url() }}" alt="" class="h-12 w-20 shrink-0 rounded-md object-cover" loading="lazy">
                                        @endif
                                        <div class="min-w-0 flex-1">
                                            <p class="flex flex-wrap items-center gap-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $post->title }}
                                                <x-filament::badge size="sm" :color="match ($post->stateLabel()) { 'Published' => 'success', 'Scheduled' => 'info', default => 'gray' }">{{ $post->stateLabel() }}</x-filament::badge>
                                                @if ($post->featured)<x-filament::badge color="warning" size="sm">Featured</x-filament::badge>@endif
                                            </p>
                                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                                <span class="font-mono">/{{ $draft->blogBase() }}/{{ $post->slug }}</span>@if ($post->category) · {{ $post->category }}@endif
                                                · {{ $post->published_at ? ($post->isScheduled() ? 'goes live '.$post->published_at->format('j M Y, H:i') : $post->published_at->format('j M Y')) : 'not published' }}
                                                · {{ $post->readingMinutes() }} min read
                                                @if ($post->editor) · edited by {{ $post->editor->name }} {{ $post->updated_at?->diffForHumans() }}@endif
                                            </p>
                                        </div>
                                        <div class="flex shrink-0 items-center gap-1">
                                            <a href="{{ $this->previewUrl($draft->blogBase().'/'.$post->slug) }}" target="_blank" rel="noopener" class="rounded-md p-1.5 text-gray-400 hover:bg-gray-50 hover:text-primary-600 dark:hover:bg-white/5" title="Preview"><x-filament::icon icon="heroicon-m-arrow-top-right-on-square" class="size-4" /><span class="sr-only">Preview {{ $post->title }}</span></a>
                                            {{ $this->rowAction('editPost', ['post' => $post->id]) }}
                                            {{ $this->rowAction('publishPost', ['post' => $post->id]) }}
                                            {{ $this->rowAction('duplicatePost', ['post' => $post->id]) }}
                                            {{ $this->rowAction('deletePost', ['post' => $post->id]) }}
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                    @elseif ($area === 'media')
                        <div class="mb-3 flex flex-wrap items-center gap-2">
                            <x-filament::input.wrapper class="w-full sm:w-72" prefix-icon="heroicon-m-magnifying-glass">
                                <x-filament::input type="search" wire:model.live.debounce.400ms="search" placeholder="Search pictures" aria-label="Search pictures" />
                            </x-filament::input.wrapper>
                            <span class="text-xs text-gray-500 dark:text-gray-400">In a blog post: <span class="font-mono">![what it shows](address)</span></span>
                        </div>
                        @php($items = $this->media())
                        @if ($items->isEmpty())
                            <x-filament::empty-state icon="heroicon-o-photo" heading="No pictures yet" description="Upload the logo, share images and pictures for pages and posts." />
                        @else
                            <ul role="list" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                                @foreach ($items as $item)
                                    <li class="overflow-hidden rounded-lg ring-1 ring-gray-950/5 dark:ring-white/10" wire:key="media-{{ $item->id }}">
                                        <img src="{{ $item->url() }}" alt="{{ $item->alt ?? '' }}" class="aspect-video w-full bg-gray-50 object-cover dark:bg-white/5" loading="lazy">
                                        <div class="space-y-1 p-2">
                                            <p class="truncate text-sm font-medium text-gray-950 dark:text-white">{{ $item->title }}</p>
                                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ $item->width }} × {{ $item->height }} · {{ \Illuminate\Support\Number::fileSize($item->bytes) }}@if (blank($item->alt)) · <span class="text-warning-600">no alt text</span>@endif</p>
                                            <input type="text" readonly value="{{ $item->url() }}" onclick="this.select()" aria-label="Address of {{ $item->title }}" class="w-full rounded-md border-0 bg-gray-50 px-2 py-1 font-mono text-[11px] text-gray-600 ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-gray-300 dark:ring-white/10">
                                            <div class="flex items-center gap-1">{{ $this->rowAction('editMedia', ['media' => $item->id]) }} {{ $this->rowAction('deleteMedia', ['media' => $item->id]) }}</div>
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                    @elseif ($area === 'header')
                        @php($header = $draft->section('header'))
                        @php($menus = $header['menus'] ?? [])
                        <p class="mb-3 text-sm text-gray-600 dark:text-gray-400">
                            Buttons: <strong>{{ $header['sign_in_label'] ?: 'no sign-in button' }}</strong> (staff sign-in) ·
                            <strong>{{ $header['trial_label'] ?: 'no trial button' }}</strong> ({{ config('platform.signup.enabled') ? 'self-service sign-up is on' : 'shown only when self-service sign-up is on' }}) ·
                            <strong>{{ $header['cta_label'] ?: 'no main button' }}</strong>@if (filled($header['cta_label'])) → <span class="font-mono">{{ $header['cta_url'] }}</span>@endif
                        </p>
                        <ul role="list" class="divide-y divide-gray-100 dark:divide-white/10">
                            @forelse ($menus as $i => $menu)
                                @php($columns = array_values(array_filter((array) ($menu['columns'] ?? []), fn ($c) => is_array($c) && ! empty($c['links']))))
                                <li class="flex flex-wrap items-start gap-3 py-3" wire:key="menu-{{ $i }}-{{ md5($menu['label'] ?? '') }}">
                                    <div class="min-w-0 flex-1">
                                        <p class="text-sm font-semibold text-gray-950 dark:text-white">{{ $menu['label'] ?? '' }}</p>
                                        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                            @if ($columns === []) Link to <span class="font-mono">{{ $menu['url'] ?: '—' }}</span>
                                            @else @foreach ($columns as $c){{ $c['heading'] ?: 'Links' }}: {{ collect($c['links'])->pluck('label')->filter()->implode(', ') }}@if (! $loop->last) · @endif @endforeach
                                            @endif
                                        </p>
                                    </div>
                                    <div class="flex shrink-0 items-center gap-1">
                                        @if ($i > 0){{ $this->rowAction('moveMenu', ['index' => $i, 'by' => -1]) }}@endif
                                        @if ($i < count($menus) - 1){{ $this->rowAction('moveMenu', ['index' => $i, 'by' => 1]) }}@endif
                                        {{ $this->rowAction('editMenu', ['index' => $i]) }}
                                        {{ $this->rowAction('deleteMenu', ['index' => $i]) }}
                                    </div>
                                </li>
                            @empty
                                <li class="py-3 text-sm text-gray-500">No menus.</li>
                            @endforelse
                        </ul>

                    @elseif ($area === 'announcement')
                        @php($a = $draft->section('announcement'))
                        <div @class(['flex flex-wrap items-center justify-center gap-2 rounded-lg bg-[#002442] px-4 py-2.5 text-sm text-white', 'opacity-50' => ! ($a['enabled'] ?? false)])>
                            @if (filled($a['badge'] ?? null))<span class="rounded-full bg-[#40D9C1] px-2 py-0.5 text-xs font-semibold text-[#002442]">{{ $a['badge'] }}</span>@endif
                            <span>{{ $a['text'] ?: 'No message' }}</span>
                            @if (filled($a['link_label'] ?? null))<span class="font-semibold underline">{{ $a['link_label'] }} →</span>@endif
                        </div>
                        <p class="mt-2 text-sm text-gray-500">{{ ($a['enabled'] ?? false) ? 'Shown above the header on every page. Visitors can dismiss it.' : 'Hidden.' }}</p>

                    @elseif ($area === 'footer')
                        @php($f = $draft->section('footer'))
                        <p class="mb-3 text-sm text-gray-600 dark:text-gray-400">{{ $f['blurb'] ?? '' }}</p>
                        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            @foreach ((array) ($f['columns'] ?? []) as $c)
                                <div><p class="text-sm font-semibold text-gray-950 dark:text-white">{{ $c['heading'] ?? '' }}</p><p class="text-xs text-gray-500">{{ collect($c['links'] ?? [])->pluck('label')->filter()->implode(' · ') }}</p></div>
                            @endforeach
                        </div>
                        <p class="mt-4 text-sm text-gray-600 dark:text-gray-400">
                            Bottom line: {{ $draft->legal() }}@if (! empty($f['legal_links'])) · {{ collect($f['legal_links'])->pluck('label')->implode(' · ') }}@endif ·
                            {{ empty($f['social']) ? 'No social media profiles yet — add LinkedIn, X, YouTube, Instagram or Facebook.' : count($f['social']).' social media '.str('profile')->plural(count($f['social'])).': '.collect($f['social'])->pluck('network')->map(fn ($n) => ucfirst($n))->implode(', ') }}
                        </p>

                    @elseif ($area === 'seo')
                        @php($seo = $draft->section('seo'))
                        @php($weak = collect($pages)->map(fn ($p) => $this->seo($p))->filter(fn ($c) => $c['score'] < $c['total'])->count())
                        <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                            <div><dt class="text-xs font-medium text-gray-500">Home page title</dt><dd class="text-gray-950 dark:text-white">{{ $seo['title'] ?? '' }}</dd></div>
                            <div><dt class="text-xs font-medium text-gray-500">Site description</dt><dd class="text-gray-950 dark:text-white">{{ $seo['description'] ?: '—' }}</dd></div>
                            <div><dt class="text-xs font-medium text-gray-500">Search engines</dt><dd class="text-gray-950 dark:text-white">{{ $draft->allowsIndexing() ? 'May list published pages and posts' : (config('website.indexing', true) ? 'Kept out' : 'Kept out by this server (WEBSITE_INDEXING=false)') }}</dd></div>
                            <div><dt class="text-xs font-medium text-gray-500">Default share image</dt><dd class="text-gray-950 dark:text-white">{{ $media->find($seo['share_image'] ?? null)?->title ?? 'None' }}</dd></div>
                            <div><dt class="text-xs font-medium text-gray-500">Organisation</dt><dd class="text-gray-950 dark:text-white">{{ $seo['org_name'] ?: $draft->name() }} · language {{ $draft->lang() }}@if (filled($seo['x_handle'] ?? null)) · X {{ '@'.$seo['x_handle'] }}@endif</dd></div>
                            <div><dt class="text-xs font-medium text-gray-500">Verified with</dt><dd class="text-gray-950 dark:text-white">{{ collect($draft->verifications())->keys()->implode(', ') ?: 'Nothing yet' }}</dd></div>
                        </dl>
                        <p class="mt-4 text-sm text-gray-600 dark:text-gray-400">{{ $weak === 0 ? 'Every page passes the SEO checks.' : $weak.' of '.count($pages).' pages have SEO suggestions — see Pages.' }} Sitemap: <span class="font-mono">{{ route('website.sitemap') }}</span> · robots: <span class="font-mono">{{ route('website.robots') }}</span></p>

                    @elseif ($area === 'redirects')
                        @php($redirects = $draft->redirects())
                        @if ($redirects === [])
                            <x-filament::empty-state icon="heroicon-o-arrows-right-left" heading="No redirects" description="Add one when a page moves or an old campaign address should land somewhere new." />
                        @else
                            <ul role="list" class="divide-y divide-gray-100 dark:divide-white/10">
                                @foreach ($redirects as $i => $redirect)
                                    <li class="flex flex-wrap items-center gap-3 py-3" wire:key="redirect-{{ $i }}-{{ md5($redirect['from']) }}">
                                        <div class="min-w-0 flex-1">
                                            <p class="flex flex-wrap items-center gap-2 text-sm text-gray-950 dark:text-white"><span class="font-mono">{{ $redirect['from'] }}</span> → <span class="font-mono">{{ $redirect['to'] }}</span>
                                                <x-filament::badge color="gray" size="sm">{{ (int) ($redirect['code'] ?? 301) === 302 ? 'Temporary 302' : 'Permanent 301' }}</x-filament::badge></p>
                                            @if (filled($redirect['note'] ?? null))<p class="text-xs text-gray-500">{{ $redirect['note'] }}</p>@endif
                                        </div>
                                        <div class="flex shrink-0 items-center gap-1">{{ $this->rowAction('editRedirect', ['index' => $i]) }} {{ $this->rowAction('deleteRedirect', ['index' => $i]) }}</div>
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                    @elseif ($area === 'marketing')
                        @php($trackers = $draft->trackers())
                        <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                            @foreach (\App\Services\Website\SiteContent::TRACKERS as $key => $meta)
                                <div><dt class="text-xs font-medium text-gray-500">{{ $meta['label'] }}</dt><dd class="font-mono text-gray-950 dark:text-white">{{ $trackers[$key] ?? '—' }}</dd></div>
                            @endforeach
                            <div><dt class="text-xs font-medium text-gray-500">Cookie banner</dt><dd class="text-gray-950 dark:text-white">{{ ['ask' => 'Asks first: nothing loads until accepted', 'notice' => 'Informs only: tools load at once', 'off' => 'No banner'][$draft->consentMode()] }}</dd></div>
                        </dl>
                        <p class="mt-4 text-sm text-gray-600 dark:text-gray-400">Nothing loads in Preview. Campaign tags (utm_*) and ad click ids are recorded with each enquiry, so you can see which campaigns bring leads.</p>

                    @elseif ($area === 'enquiries')
                        <div class="mb-3 flex flex-wrap gap-2" role="group" aria-label="Show enquiries">
                            @foreach (['new' => 'New', 'contacted' => 'Contacted', 'qualified' => 'Qualified', 'closed' => 'Closed', 'all' => 'All'] as $key => $label)
                                <x-filament::button size="xs" :color="$enquiryFilter === $key ? 'primary' : 'gray'" :outlined="$enquiryFilter !== $key" wire:click="filterEnquiries('{{ $key }}')">{{ $label }}</x-filament::button>
                            @endforeach
                        </div>
                        @php($rows = $this->enquiries())
                        @if ($rows->isEmpty())
                            <x-filament::empty-state icon="heroicon-o-inbox" heading="No {{ $enquiryFilter === 'all' ? '' : $enquiryFilter.' ' }}enquiries" description="Submissions from the website's contact forms appear here." />
                        @else
                            <ul role="list" class="divide-y divide-gray-100 dark:divide-white/10">
                                @foreach ($rows as $enquiry)
                                    <li class="flex flex-wrap items-start gap-3 py-3" wire:key="enq-{{ $enquiry->id }}">
                                        <div class="min-w-0 flex-1 space-y-0.5">
                                            <p class="flex flex-wrap items-center gap-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $enquiry->name }}
                                                <span class="font-normal text-gray-500">· {{ $enquiry->company ?: 'No company given' }}@if ($enquiry->job_title) · {{ $enquiry->job_title }}@endif</span>
                                                <x-filament::badge :color="$enquiry->status->color()" size="sm">{{ $enquiry->status->label() }}</x-filament::badge>
                                                @if ($enquiry->interest)<x-filament::badge color="gray" size="sm">{{ $enquiry->interest }}</x-filament::badge>@endif
                                            </p>
                                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                                <a href="mailto:{{ $enquiry->email }}" class="underline">{{ $enquiry->email }}</a>@if ($enquiry->phone) · <a href="tel:{{ $enquiry->phone }}" class="underline">{{ $enquiry->phone }}</a>@endif
                                                @if ($enquiry->team_size) · {{ \App\Services\Website\WebsiteEnquiryService::TEAM_SIZES[$enquiry->team_size] ?? $enquiry->team_size }} employees @endif
                                                · {{ $enquiry->created_at?->format('j M Y, H:i') }}@if ($enquiry->source_path) · from <span class="font-mono">{{ $enquiry->source_path }}</span>@endif
                                            </p>
                                            @if ($source = \App\Services\Website\WebsiteEnquiryService::attributionSummary($enquiry->attribution))
                                                <p class="text-xs text-gray-500"><x-filament::badge color="info" size="sm" icon="heroicon-m-signal">{{ $source }}</x-filament::badge>@if ($enquiry->attribution['landing'] ?? null) first page <span class="font-mono">{{ $enquiry->attribution['landing'] }}</span>@endif</p>
                                            @endif
                                            @if ($enquiry->message)<p class="whitespace-pre-line text-sm text-gray-700 dark:text-gray-300">{{ $enquiry->message }}</p>@endif
                                            @if ($enquiry->handler)<p class="text-xs text-gray-400">{{ $enquiry->status->label() }} by {{ $enquiry->handler->name }} · {{ $enquiry->handled_at?->diffForHumans() }}</p>@endif
                                        </div>
                                        <div class="flex shrink-0 items-center gap-1">{{ $this->rowAction('enquiryStatus', ['enquiry' => $enquiry->id]) }} {{ $this->rowAction('eraseEnquiry', ['enquiry' => $enquiry->id]) }}</div>
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                    @elseif ($area === 'site')
                        @php($site = $draft->section('site'))
                        <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                            <div><dt class="text-xs font-medium text-gray-500">Website</dt><dd class="text-gray-950 dark:text-white">{{ ($site['enabled'] ?? false) ? 'On' : 'Off: "/" opens the staff sign-in' }}</dd></div>
                            <div><dt class="text-xs font-medium text-gray-500">Name</dt><dd class="text-gray-950 dark:text-white">{{ $site['name'] ?? '' }}@if (filled($site['tagline'] ?? null)) · {{ $site['tagline'] }}@endif</dd></div>
                            <div><dt class="text-xs font-medium text-gray-500">Sales e-mail</dt><dd class="text-gray-950 dark:text-white">{{ $site['contact_email'] ?: '—' }}</dd></div>
                            <div><dt class="text-xs font-medium text-gray-500">Sales phone</dt><dd class="text-gray-950 dark:text-white">{{ $site['contact_phone'] ?: '—' }}</dd></div>
                            <div><dt class="text-xs font-medium text-gray-500">Logo</dt><dd class="text-gray-950 dark:text-white">{{ $media->find($site['logo'] ?? null)?->title ?? 'RecruitmentEdge wordmark' }}</dd></div>
                            <div><dt class="text-xs font-medium text-gray-500">Favicon</dt><dd class="text-gray-950 dark:text-white">{{ $media->find($site['favicon'] ?? null)?->title ?? 'Default icon' }}</dd></div>
                            <div><dt class="text-xs font-medium text-gray-500">Page not found</dt><dd class="text-gray-950 dark:text-white">{{ $site['not_found_title'] ?: '—' }}</dd></div>
                            <div><dt class="text-xs font-medium text-gray-500">New enquiries e-mailed to</dt><dd class="text-gray-950 dark:text-white">{{ config('website.enquiries.notify') ?: 'Nobody (set WEBSITE_ENQUIRY_NOTIFY_EMAIL on the server)' }}</dd></div>
                        </dl>

                    @elseif ($area === 'legal')
                        @php($legal = $draft->section('legal'))
                        @php($missing = \App\Services\Website\SiteLegal::missing($draft))
                        @if ($missing !== [])
                            <p class="mb-3 text-sm text-gray-600 dark:text-gray-400"><x-filament::badge color="warning" size="sm">To fill in</x-filament::badge> {{ implode(' · ', $missing) }} — the legal pages say "[to be confirmed]" until then.</p>
                        @endif
                        <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                            <div><dt class="text-xs font-medium text-gray-500">Company</dt><dd class="text-gray-950 dark:text-white">{{ $legal['company'] ?: '—' }}</dd></div>
                            <div><dt class="text-xs font-medium text-gray-500">Registered office</dt><dd class="text-gray-950 dark:text-white">{{ $legal['registered_office'] ?: '—' }}@if (filled($legal['city'] ?? null)) · {{ $legal['city'] }}@endif</dd></div>
                            <div><dt class="text-xs font-medium text-gray-500">Legal e-mail</dt><dd class="text-gray-950 dark:text-white">{{ $legal['email'] ?: '—' }}</dd></div>
                            <div><dt class="text-xs font-medium text-gray-500">Grievance officer</dt><dd class="text-gray-950 dark:text-white">{{ $legal['grievance_name'] ?: '—' }}@if (filled($legal['grievance_email'] ?? null)) · {{ $legal['grievance_email'] }}@endif</dd></div>
                        </dl>
                        <p class="mt-4 text-sm text-gray-600 dark:text-gray-400">Used by <span class="font-mono">/privacy-policy</span>, <span class="font-mono">/terms</span> and <span class="font-mono">/cookie-policy</span>. They are starting drafts: have legal counsel approve them.</p>

                    @elseif ($area === 'sign_in')
                        @php($s = $draft->signIn())
                        <div class="mx-auto max-w-sm rounded-xl p-4 ring-1 ring-gray-950/10 dark:ring-white/10">
                            <p class="text-center text-sm font-semibold text-gray-950 dark:text-white">Sign in</p>
                            @if (($s['notice_enabled'] ?? false) && filled($s['notice_text'] ?? null))
                                <p @class(['mt-2 rounded-lg px-3 py-2 text-xs', 'bg-warning-50 text-warning-800' => ($s['notice_tone'] ?? 'info') === 'warning', 'bg-primary-50 text-primary-800' => ($s['notice_tone'] ?? 'info') !== 'warning'])>{{ $s['notice_text'] }}</p>
                            @endif
                            <div class="mt-3 space-y-2"><div class="h-8 rounded-md bg-gray-100 dark:bg-white/5"></div><div class="h-8 rounded-md bg-gray-100 dark:bg-white/5"></div><div class="h-8 rounded-md bg-primary-600"></div></div>
                            @if (filled($s['help_url'] ?? null))<p class="mt-2 text-center text-xs underline">{{ $s['help_label'] ?: 'Need help signing in?' }}</p>@endif
                        </div>
                        <p class="mt-3 text-sm text-gray-600 dark:text-gray-400">Shown on the staff sign-in pages (organisations and the platform) once published.</p>

                    @elseif ($area === 'team')
                        <p class="mb-3 text-sm text-gray-600 dark:text-gray-400">Members sign in at <a href="{{ url('/studio') }}" class="underline" target="_blank">{{ url('/studio') }}</a>{{ config('identity.mfa.enforce') ? ' with an authenticator app' : '' }}. They see only the website, never an organisation's data.</p>
                        @php($members = $this->members())
                        @if ($members->isEmpty())
                            <x-filament::empty-state icon="heroicon-o-user-group" heading="No one on the website team yet" description="Invite your digital marketing, social media, SEO and content people — each with only the permissions they need." />
                        @else
                            <ul role="list" class="divide-y divide-gray-100 dark:divide-white/10">
                                @foreach ($members as $member)
                                    <li class="flex flex-wrap items-start gap-3 py-3" wire:key="member-{{ $member->id }}">
                                        <div class="min-w-0 flex-1">
                                            <p class="flex flex-wrap items-center gap-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $member->name }} <span class="font-normal text-gray-500">· {{ $member->email }}</span>
                                                <x-filament::badge size="sm" :color="$member->website_suspended_at ? 'danger' : ($member->website_joined_at ? 'success' : 'info')">{{ $member->website_suspended_at ? 'Suspended' : ($member->website_joined_at ? 'Active' : 'Invited') }}</x-filament::badge>
                                                <x-filament::badge color="gray" size="sm">{{ \App\Services\Website\WebsiteAccess::roleLabel($member->website_role) }}</x-filament::badge>
                                            </p>
                                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ collect(\App\Services\Website\WebsiteAccess::clean((array) $member->website_permissions))->map(fn ($p) => \App\Enums\WebsitePermission::from($p)->label())->implode(' · ') }}</p>
                                        </div>
                                        <div class="flex shrink-0 flex-wrap items-center gap-1">
                                            {{ $this->rowAction('editMember', ['member' => $member->id]) }}
                                            {{ $this->rowAction('resendInvite', ['member' => $member->id]) }}
                                            {{ $this->rowAction('copyInviteLink', ['member' => $member->id]) }}
                                            {{ $this->rowAction('suspendMember', ['member' => $member->id]) }}
                                            {{ $this->rowAction('removeMember', ['member' => $member->id]) }}
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                    @elseif ($area === 'history')
                        @php($versions = $this->website()->history())
                        @if ($versions->isEmpty())
                            <x-filament::empty-state icon="heroicon-o-clock" heading="Nothing published yet" description="Each Publish keeps a version here that you can restore." />
                        @else
                            <ul role="list" class="divide-y divide-gray-100 dark:divide-white/10">
                                @foreach ($versions as $version)
                                    <li class="flex flex-wrap items-center gap-3 py-3" wire:key="rev-{{ $version->id }}">
                                        <div class="min-w-0 flex-1">
                                            <p class="flex flex-wrap items-center gap-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $version->published_at?->format('j M Y, H:i') }}
                                                <x-filament::badge size="sm" :color="$version->status === \App\Enums\WebsiteRevisionStatus::Published ? 'success' : 'gray'">{{ $version->status->label() }}</x-filament::badge></p>
                                            <p class="text-xs text-gray-500">{{ $version->publisher?->name ?? 'Unknown' }}@if ($version->note) · “{{ $version->note }}”@endif</p>
                                        </div>
                                        <div class="shrink-0">{{ $this->rowAction('restore', ['revision' => $version->id]) }}</div>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    @endif
                </div>
            </section>
        </div>
    </div>
</x-filament-panels::page>
