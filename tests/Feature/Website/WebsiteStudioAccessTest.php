<?php

use App\Enums\PlatformRole;
use App\Enums\WebsitePermission;
use App\Enums\WebsiteRole;
use App\Filament\Platform\Pages\Website;
use App\Filament\Studio\Pages\WebsiteStudio;
use App\Models\User;
use App\Services\Website\WebsiteAccess;
use App\Services\Website\WebsiteEnquiryService;
use App\Services\Website\WebsiteMediaLibrary;
use App\Services\Website\WebsitePostService;
use App\Services\Website\WebsiteService;
use App\Services\Website\WebsiteTeamService;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Platform\PlatformWorld;

/*
 * Who reaches the website editor. A website team member signs in to /studio only and does only what their permissions
 * say; the services refuse the rest even when the page is bypassed.
 */
beforeEach(function (): void {
    $this->withoutVite();
    $this->platform = PlatformWorld::build($this->tenant);
    $this->owner = PlatformWorld::operator('owner@platform.test', PlatformRole::Owner);
});

/**
 * @param  list<WebsitePermission>  $permissions
 */
function websiteAccessMember(array $permissions, string $email = 'writer@agency.test'): User
{
    $member = app(WebsiteTeamService::class)->invite('Site Writer', $email, array_map(fn (WebsitePermission $permission): string => $permission->value, $permissions), test()->owner, sendEmail: false);
    app(WebsiteTeamService::class)->joined($member);

    return $member->fresh();
}

test('a website team member works in the studio and reaches neither an organisation nor the platform', function (): void {
    $member = websiteAccessMember(WebsiteRole::Manager->permissions());

    expect($member->canAccessPanel(Filament::getPanel('studio')))->toBeTrue()
        ->and($member->canAccessPanel(Filament::getPanel('admin')))->toBeFalse()
        ->and($member->canAccessPanel(Filament::getPanel('platform')))->toBeFalse()
        ->and($member->canAccessTenant($this->tenant))->toBeFalse();

    $this->actingAs($member)->get('/studio/website')->assertOk()->assertSee('Website studio');
    $this->actingAs($member->fresh())->get('/admin/acme')->assertRedirect(Filament::getPanel('admin')->getLoginUrl());
    $this->actingAs($member->fresh())->get('/platform/website')->assertRedirect(Filament::getPanel('platform')->getLoginUrl());
    $this->actingAs($member->fresh())->get('/platform/tenants')->assertRedirect(Filament::getPanel('platform')->getLoginUrl());
});

test('recruiting staff and operators without the website are refused by the studio', function (): void {
    $staff = $this->platform->identity->adminA;

    expect($staff->canAccessPanel(Filament::getPanel('studio')))->toBeFalse()
        ->and($this->platform->support->canAccessPanel(Filament::getPanel('studio')))->toBeFalse();

    $this->actingAs($staff)->get('/studio/website')->assertRedirect(Filament::getPanel('studio')->getLoginUrl());
    $this->assertGuest();
});

test('the preview needs website access', function (): void {
    $this->get('/site-preview')->assertRedirect(Filament::getPanel('studio')->getLoginUrl());
    $this->actingAs($this->platform->identity->adminA, 'web')->get('/site-preview')->assertNotFound();
    $this->actingAs(websiteAccessMember([WebsitePermission::Seo]), 'web')->get('/site-preview/pricing')->assertOk()->assertSee('Back to the editor');
});

test('each person sees only the areas their permissions open', function (array $permissions, array $areas): void {
    $this->actingAs(websiteAccessMember($permissions));
    Filament::setCurrentPanel('studio');

    expect(array_keys(Livewire::test(WebsiteStudio::class)->instance()->areas()))->toBe($areas);
})->with([
    'content writer' => [WebsiteRole::Editor->permissions(), ['overview', 'pages', 'blog', 'media', 'header', 'announcement', 'footer']],
    'SEO specialist' => [WebsiteRole::Seo->permissions(), ['overview', 'pages', 'blog', 'media', 'header', 'announcement', 'footer', 'seo', 'redirects']],
    'digital marketer' => [WebsiteRole::Marketing->permissions(), ['overview', 'pages', 'blog', 'media', 'header', 'announcement', 'footer', 'seo', 'redirects', 'marketing', 'enquiries']],
    'social media marketer' => [WebsiteRole::SocialMedia->permissions(), ['overview', 'pages', 'blog', 'media', 'header', 'announcement', 'footer', 'marketing']],
    'website manager' => [WebsiteRole::Manager->permissions(), ['overview', 'pages', 'blog', 'media', 'header', 'announcement', 'footer', 'seo', 'redirects', 'marketing', 'enquiries', 'site', 'legal', 'history']],
    'only the leads' => [[WebsitePermission::Leads], ['overview', 'enquiries']],
]);

test('a member opens and edits their own area, and another area stays shut', function (): void {
    $this->actingAs(websiteAccessMember([WebsitePermission::Marketing]));
    Filament::setCurrentPanel('studio');

    Livewire::test(WebsiteStudio::class)
        ->call('open', 'marketing')->assertSet('area', 'marketing')
        ->callAction('editMarketing', data: ['ga4_id' => 'G-AB12CD34EF'])->assertHasNoFormErrors()
        ->call('open', 'team')->assertSet('area', 'marketing')
        ->assertActionHidden('editSeo')
        ->assertActionHidden('editSite')
        ->assertActionHidden('inviteMember')
        ->assertActionHidden('publish');

    expect(app(WebsiteService::class)->draft()->section('marketing')['ga4_id'])->toBe('G-AB12CD34EF');
});

test('the services refuse what the page would not show', function (): void {
    $member = websiteAccessMember([WebsitePermission::Leads]);
    $website = app(WebsiteService::class);

    foreach ([
        fn () => $website->saveArea('seo', ['title' => 'Mine'], $member),
        fn () => $website->saveArea('site', ['enabled' => false], $member),
        fn () => $website->saveArea('sign_in', ['notice_enabled' => true], $member),
        fn () => $website->savePage(null, ['title' => 'Mine', 'slug' => 'mine', 'blocks' => []], $member),
        fn () => $website->publish($member),
        fn () => app(WebsitePostService::class)->save(null, ['title' => 'Mine', 'body' => 'x'], $member),
        fn () => app(WebsiteMediaLibrary::class)->store(base_path('public/favicon.ico'), 'a.png', null, null, $member),
        fn () => app(WebsiteTeamService::class)->invite('Friend', 'friend@agency.test', ['content'], $member),
        fn () => app(WebsiteEnquiryService::class)->export(null, websiteAccessMember([WebsitePermission::Content], 'pages@agency.test')),
    ] as $attempt) {
        expect($attempt)->toThrow(DomainException::class);
    }

    expect($website->draftRevision())->toBeNull()->and(User::query()->where('email', 'friend@agency.test')->exists())->toBeFalse();
});

test('enquiries and the team cannot be read through a crafted call', function (string $method): void {
    $this->actingAs(websiteAccessMember([WebsitePermission::Content]));
    Filament::setCurrentPanel('studio');

    Livewire::test(WebsiteStudio::class)->call($method)->assertForbidden();
})->with(['enquiries', 'members', 'draft', 'websiteUser']);

test('sales sees the enquiries in the platform panel and nothing else of the website', function (): void {
    $sales = PlatformWorld::operator('sales@platform.test', PlatformRole::Sales);
    Filament::setCurrentPanel('platform');

    $this->actingAs($sales);
    expect(array_keys(Livewire::test(Website::class)->instance()->areas()))->toBe(['overview', 'enquiries']);

    $this->actingAs($this->platform->support);
    expect(Website::canAccess())->toBeFalse();
});

test('a suspended or removed member is out at once', function (): void {
    $member = websiteAccessMember(WebsiteRole::Editor->permissions());

    app(WebsiteTeamService::class)->setSuspended($member, true, $this->owner);
    expect(WebsiteAccess::canEnter($member->fresh()))->toBeFalse();
    $this->actingAs($member->fresh())->get('/studio/website')->assertRedirect(Filament::getPanel('studio')->getLoginUrl());

    app(WebsiteTeamService::class)->setSuspended($member->fresh(), false, $this->owner);
    expect(WebsiteAccess::canEnter($member->fresh()))->toBeTrue();

    app(WebsiteTeamService::class)->remove($member->fresh(), $this->owner);
    expect(WebsiteAccess::canEnter($member->fresh()))->toBeFalse()
        ->and($member->fresh()->canAccessPanel(Filament::getPanel('studio')))->toBeFalse();
});

test('where multi-factor authentication is enforced, the studio asks for it before the editor', function (): void {
    config(['identity.mfa.enforce' => true]);
    $member = websiteAccessMember(WebsiteRole::Editor->permissions());

    $response = $this->actingAs($member)->get('/studio/website');

    expect($response->isRedirect())->toBeTrue()->and($response->headers->get('Location'))->toContain('multi-factor');
    $this->actingAs($member->fresh())->get('/site-preview')->assertRedirect();
});
