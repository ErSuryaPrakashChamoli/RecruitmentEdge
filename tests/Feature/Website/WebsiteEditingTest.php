<?php

use App\Enums\PlatformRole;
use App\Enums\WebsitePostStatus;
use App\Enums\WebsiteRevisionStatus;
use App\Filament\Pages\Auth\StaffLogin;
use App\Filament\Platform\Pages\Website;
use App\Models\AuditLog;
use App\Models\WebsitePost;
use App\Models\WebsiteRevision;
use App\Services\Tenancy\TenantContext;
use App\Services\Website\SeoChecks;
use App\Services\Website\SiteContent;
use App\Services\Website\SiteDefaults;
use App\Services\Website\WebsiteMediaLibrary;
use App\Services\Website\WebsitePostService;
use App\Services\Website\WebsiteService;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Platform\PlatformWorld;

/*
 * Editing the website in the platform panel: one shared draft that visitors never see until Publish, addresses that
 * cannot collide with the application, pictures, posts, the SEO score, the sign-in notice and the history.
 */
beforeEach(function (): void {
    $this->withoutVite();
    $this->owner = PlatformWorld::operator('owner@platform.test', PlatformRole::Owner);
    $this->website = app(WebsiteService::class);
    $this->actingAs($this->owner);
    Filament::setCurrentPanel('platform');
});

test('every area of the editor opens', function (): void {
    TenantContext::current()->runWithoutTenant(fn () => WebsitePost::factory()->published()->create(['title' => 'A post in the list']));
    $this->website->saveArea('announcement', ['text' => 'New text'], $this->owner);
    $page = Livewire::test(Website::class);

    foreach (array_keys($page->instance()->areas()) as $area) {
        $page->call('open', $area)->assertOk()->assertSet('area', $area);
    }

    expect(array_keys($page->instance()->areas()))->toHaveCount(16);
    $page->call('open', 'blog')->assertSee('A post in the list');
    $page->call('open', 'pages')->assertSee('Pricing')->assertSee('SEO');
});

test('a change waits in the draft until it is published, and can be restored later', function (): void {
    Livewire::test(Website::class)->callAction('editAnnouncement', data: ['enabled' => true, 'text' => 'Meet us at the hiring summit', 'badge' => '', 'link_label' => '', 'link_url' => ''])->assertHasNoFormErrors();

    expect($this->website->changedAreas())->toBe([WebsiteService::AREAS['announcement']]);
    $this->get('/')->assertDontSee('Meet us at the hiring summit');

    Livewire::test(Website::class)->callAction('publish', data: ['note' => 'Summit week']);
    $this->get('/')->assertSee('Meet us at the hiring summit');

    $first = WebsiteRevision::query()->where('status', WebsiteRevisionStatus::Published->value)->sole();
    $this->website->saveArea('announcement', ['text' => 'The summit is over'], $this->owner);
    $this->website->publish($this->owner);
    $this->website->restore($first->fresh(), $this->owner);

    expect($this->website->draft()->section('announcement')['text'])->toBe('Meet us at the hiring summit')
        ->and($this->website->published()->section('announcement')['text'])->toBe('The summit is over');

    Livewire::test(Website::class)->callAction('discard');

    expect($this->website->draftRevision())->toBeNull()
        ->and(AuditLog::query()->withoutTenancy()->whereIn('action', ['website_published', 'website_restored', 'website_draft_discarded'])->where('user_id', $this->owner->id)->count())->toBe(4);
});

test('a page is added from a template, written and published', function (): void {
    Livewire::test(Website::class)->call('open', 'pages')
        ->callAction('addPage', data: ['template' => 'landing', 'title' => 'Campus drive', 'slug' => 'campus-drive', 'status' => 'published'])->assertHasNoFormErrors();

    $page = $this->website->draft()->page('campus-drive');
    $page['blocks'][0]['data']['title'] = 'Hire the class of this year';
    $this->website->savePage('campus-drive', $page, $this->owner);
    $this->get('/campus-drive')->assertNotFound();
    $this->website->publish($this->owner);

    $this->get('/campus-drive')->assertOk()->assertSee('Hire the class of this year');
});

test('a page can be edited in its wizard without losing sections', function (): void {
    $before = $this->website->draft()->page('about');

    Livewire::test(Website::class)->call('open', 'pages')
        ->callAction('editPage', data: ['title' => 'About MarkEdge'], arguments: ['slug' => 'about'])->assertHasNoFormErrors();

    $after = $this->website->draft()->page('about');

    expect($after['title'])->toBe('About MarkEdge')
        ->and(array_column($after['blocks'], 'type'))->toBe(array_column($before['blocks'], 'type'))
        ->and($after['blocks'][1]['data']['body'])->toBe($before['blocks'][1]['data']['body']);
});

test('a page address cannot take over the application or the blog', function (string $slug): void {
    expect(fn () => $this->website->savePage(null, ['title' => 'Clash', 'slug' => $slug, 'blocks' => []], $this->owner))->toThrow(DomainException::class);
})->with(['admin', 'platform/anything', 'studio', 'careers/acme', 'portal', 'signup', 'blog/mine', 'Pricing Page', 'pricing']);

test('moving a page sends the old address to the new one', function (): void {
    $this->website->savePage('about', ['slug' => 'company'] + $this->website->draft()->page('about'), $this->owner, redirectOld: true);
    $this->website->publish($this->owner);

    $this->get('/about')->assertStatus(301)->assertRedirect(url('/company'));
    $this->get('/company')->assertOk();
});

test('a redirect cannot shadow a page, loop or leave the site unsafely', function (array $redirect): void {
    expect(fn () => $this->website->saveRedirect(null, $redirect + ['code' => '301'], $this->owner))->toThrow(DomainException::class);
})->with([
    'a live page' => [['from' => '/pricing', 'to' => '/']],
    'itself' => [['from' => '/old', 'to' => '/old/']],
    'the application' => [['from' => '/admin', 'to' => '/']],
    'a script' => [['from' => '/old', 'to' => 'javascript:alert(1)']],
    'another host without https' => [['from' => '/old', 'to' => '//evil.test']],
]);

test('only real pictures are accepted, stored under a name of ours, and kept while in use', function (): void {
    $media = app(WebsiteMediaLibrary::class);
    $svg = tempnam(sys_get_temp_dir(), 'svg');
    file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

    expect(fn () => $media->store($svg, 'logo.png', null, null, $this->owner))->toThrow(DomainException::class, 'SVG');
    unlink($svg);

    // The fake upload's file lasts only as long as the object, so keep hold of it.
    $upload = UploadedFile::fake()->image('team photo.png', 1200, 630);
    $picture = $media->store($upload->getRealPath(), 'team photo.png', null, 'The team', $this->owner);

    expect($picture->path)->toStartWith('website/')->not->toContain('team')
        ->and($picture->width)->toBe(1200);
    Storage::disk('public')->assertExists($picture->path);

    $this->website->saveArea('seo', ['share_image' => $picture->key], $this->owner);
    expect(fn () => $media->delete($picture, $this->owner))->toThrow(DomainException::class, 'Still in use');

    $this->website->discardDraft($this->owner);
    app()->forgetInstance(WebsiteMediaLibrary::class);
    app(WebsiteMediaLibrary::class)->delete($picture, $this->owner);
    Storage::disk('public')->assertMissing($picture->path);
});

test('a writer drafts a post and a publisher puts it live', function (): void {
    Livewire::test(Website::class)->call('open', 'blog')
        ->callAction('addPost', data: ['title' => 'Interview panels that decide', 'body' => 'Agree on the scorecard first.', 'status' => 'draft'])->assertHasNoFormErrors();

    $post = WebsitePost::query()->sole();
    expect($post->status)->toBe(WebsitePostStatus::Draft)->and($post->slug)->toBe('interview-panels-that-decide');
    $this->get('/blog/'.$post->slug)->assertNotFound();

    app(WebsitePostService::class)->setStatus($post, WebsitePostStatus::Published, $this->owner);
    $this->get('/blog/'.$post->slug)->assertOk()->assertSee('Agree on the scorecard first.');
});

test('the SEO score names what is missing on a page', function (): void {
    $site = new SiteContent(SiteDefaults::content());
    $weak = SeoChecks::page($site, SiteDefaults::page('thin', 'Thin', [SiteDefaults::block('text', ['body' => 'Hello'])]));
    $strong = SeoChecks::page($site, SiteDefaults::page('offers', 'Offers', [SiteDefaults::block('hero', ['title' => 'Offers'])],
        'Offer letters and approvals for hiring teams', str_repeat('Offers that are right the first time. ', 3)));

    expect($weak['score'])->toBeLessThan(3)->and(implode(' ', $weak['issues']))->toContain('main heading')->toContain('search description')
        ->and($strong)->toBe(['score' => 4, 'total' => 4, 'issues' => []]);
});

test('every built-in page passes its own search checks', function (): void {
    $site = new SiteContent(SiteDefaults::content());
    $weak = collect($site->pages())->mapWithKeys(fn (array $page): array => ['/'.$page['slug'] => SeoChecks::page($site, $page)['issues']])->filter();

    expect($weak->all())->toBe([])
        ->and(collect($site->pages())->pluck('seo_title')->filter()->duplicates()->all())->toBe([]);
});

test('a shared link always carries a picture and a title that names the product', function (): void {
    foreach (['/', '/product', '/contact', '/blog'] as $address) {
        $this->get($address)->assertOk()
            ->assertSee('<meta property="og:image" content="'.asset('website-share.png').'">', false)
            ->assertSeeInOrder(['<title>', 'RecruitmentEdge', '</title>'], false);
    }

    expect(getimagesize(public_path('website-share.png')))->toMatchArray([1200, 630, 'mime' => 'image/png']);
});

test('the notice for staff shows on the sign-in page once published, as plain text', function (): void {
    $this->website->saveArea('sign_in', ['notice_enabled' => true, 'notice_tone' => 'warning', 'notice_text' => 'Maintenance <b>tonight</b>', 'help_label' => 'Get help', 'help_url' => '/contact'], $this->owner);
    $this->website->publish($this->owner);
    auth()->logout();
    Filament::setCurrentPanel('admin');

    Livewire::test(StaffLogin::class)->assertSee('Maintenance <b>tonight</b>')->assertSee('Get help')->assertDontSee('<b>tonight</b>', false);
});
