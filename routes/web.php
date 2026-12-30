<?php

use App\Http\Controllers\CandidateDocumentsZipController;
use App\Http\Controllers\Careers\CareerSiteController;
use App\Http\Controllers\Identity\TenantInvitationController;
use App\Http\Controllers\Integrations\CalendarOAuthController;
use App\Http\Controllers\InterviewResumeController;
use App\Http\Controllers\Platform\SignupController;
use App\Http\Controllers\PrivateFileController;
use App\Http\Controllers\QueueHealthController;
use App\Http\Controllers\Webhooks\BillingWebhookController;
use App\Http\Controllers\Webhooks\CommunicationWebhookController;
use App\Http\Controllers\Website\SiteController;
use App\Http\Middleware\EnforceStaffAccess;
use App\Http\Middleware\EnsureStaffMfa;
use App\Http\Middleware\ResolveTenantFromRoute;
use App\Services\Website\WebsiteService;
use Illuminate\Support\Facades\Route;

// The public website (App\Services\Website, platform level — no tenant): the home page here, the CMS pages through the
// fallback route at the end of this file. Editors work in Platform → Website or the Website studio (/studio).
Route::get('/', [SiteController::class, 'home'])->name('website.home');
Route::get('robots.txt', [SiteController::class, 'robots'])->name('website.robots');
Route::get('sitemap.xml', [SiteController::class, 'sitemap'])->name('website.sitemap');
Route::get('feed.xml', [SiteController::class, 'feed'])->name('website.feed');
// "Talk to sales": anonymous, so limited per visitor address (the 'website-enquiry' limiter) with a honeypot field.
Route::post('enquiry', [SiteController::class, 'enquire'])->middleware('throttle:website-enquiry')->name('website.enquiry');
// The draft, for the website team and operators who work on the website (SiteController::preview checks the session).
Route::get('site-preview/{slug?}', [SiteController::class, 'preview'])->where('slug', WebsiteService::SLUG_PATTERN)->name('website.preview');

// SaaS-1: the candidate portal and the careers site live under their tenant (ResolveTenantFromRoute).
Route::prefix('portal/{tenant}')->middleware(ResolveTenantFromRoute::class)->name('portal.')->group(base_path('routes/portal.php'));

// Phase 5 provider callbacks — authenticated by provider signature, not session/CSRF.
Route::prefix('webhooks')->middleware('throttle:webhooks')->group(function (): void {
    Route::get('communications/{provider}', [CommunicationWebhookController::class, 'verify'])->name('webhooks.communications.verify');
    Route::post('communications/{provider}', [CommunicationWebhookController::class, 'handle'])->name('webhooks.communications');
    // SaaS-4: payment provider notifications (signature-verified, stored once, processed on the queue).
    Route::post('billing/{provider}', BillingWebhookController::class)->name('webhooks.billing');
});

// Phase 5 OAuth connect flow for an employee's own calendar (staff session).
// SaaS-1: connecting starts inside a tenant; the provider's fixed (pre-registered) callback URL
// carries no tenant, so the controller keeps it in the session beside the OAuth state.
Route::middleware(['auth', 'throttle:calendar-oauth'])->prefix('integrations/calendar')->name('integrations.calendar.')->group(function (): void {
    Route::get('{tenant}/{provider}/connect', [CalendarOAuthController::class, 'redirect'])->middleware(ResolveTenantFromRoute::class)->name('connect');
    Route::get('{provider}/callback', [CalendarOAuthController::class, 'callback'])->name('callback');
});

// Phase 8.8 (SEC-88-17): private files (resumes, documents) — only for the signed-in staff user the
// short-lived signed link was issued to; replaces the open `storage/{path}` route.
Route::get('files/private', PrivateFileController::class)
    ->middleware(['signed:relative', EnforceStaffAccess::class, 'auth:web', EnsureStaffMfa::class, 'throttle:private-files'])
    ->name('files.private');
// The resume of an interview's candidate with its phone numbers and email blacked out, for the interviewer (owner,
// 2026-12-22): the same signed, user- and tenant-bound link as files.private.
Route::get('files/interview-resume', InterviewResumeController::class)
    ->middleware(['signed:relative', EnforceStaffAccess::class, 'auth:web', EnsureStaffMfa::class, 'throttle:private-files'])
    ->name('files.interview-resume');
// Every document of a candidate in one ZIP (owner, 2026-12-30): the same signed, user- and tenant-bound link.
Route::get('files/candidate-documents', CandidateDocumentsZipController::class)
    ->middleware(['signed:relative', EnforceStaffAccess::class, 'auth:web', EnsureStaffMfa::class, 'throttle:private-files'])
    ->name('files.candidate-documents');

// SaaS-2: tenant invitations (staff session). The tenant is the invitation's own, found from the
// token's hash — never from the URL; the token leaves the URL at the first request.
Route::prefix('invitations')->middleware('throttle:invitations')->name('invitations.')->group(function (): void {
    Route::get('/', [TenantInvitationController::class, 'show'])->name('show');
    Route::post('accept', [TenantInvitationController::class, 'accept'])->name('accept');
    Route::post('register', [TenantInvitationController::class, 'register'])->name('register');
    // SaaS-5 (S2-A3): the link carries the token in its query string, which the access log never
    // records (LogFormat %U). The path form stays for links sent before.
    Route::get('open', [TenantInvitationController::class, 'openLink'])->name('link');
    Route::get('{token}', [TenantInvitationController::class, 'open'])->where('token', '[A-Za-z0-9]{64}')->name('open');
});

// Self-service sign-up (platform level: the workspace does not exist yet). 404 while switched off.
Route::prefix('signup')->name('signup.')->group(function (): void {
    Route::get('/', [SignupController::class, 'create'])->name('create');
    Route::post('/', [SignupController::class, 'store'])->middleware('throttle:signup')->name('store');
    Route::get('sent', [SignupController::class, 'sent'])->name('sent');
});

// Phase 5 public career site (applications flow into the existing candidate pipeline).
// Phase 8.7 (D8.7-021): queue health for external monitoring (administrators or a bearer token).
Route::get('health/queue', QueueHealthController::class)->middleware('throttle:60,1')->name('health.queue');

Route::prefix('careers/{tenant}')->middleware(ResolveTenantFromRoute::class)->name('careers.')->group(function (): void {
    Route::get('/', [CareerSiteController::class, 'index'])->name('index');
    Route::get('feed.xml', [CareerSiteController::class, 'feed'])->name('feed');
    Route::get('{slug}', [CareerSiteController::class, 'show'])->name('show');
    Route::post('{slug}/apply', [CareerSiteController::class, 'apply'])->middleware('throttle:career-apply')->name('apply');
    Route::get('{slug}/applied', [CareerSiteController::class, 'applied'])->name('applied');
});

// Any other path: a website page, the blog, a redirect from an old address, or the website's own 404
// (SiteController::page). A fallback, so every route above — and every panel route — wins over it. Never an address
// under /api or /webhooks: a machine posting to one that does not exist gets a plain 404, not "method not allowed".
Route::get('{slug}', [SiteController::class, 'page'])->where('slug', '(?!(?:api|webhooks)(?:/|$)).*')->fallback()->name('website.page');
