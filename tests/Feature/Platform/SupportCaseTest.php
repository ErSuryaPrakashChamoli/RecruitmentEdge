<?php

use App\Enums\PlatformRole;
use App\Enums\SupportCaseStatus;
use App\Enums\SupportModule;
use App\Enums\SupportSeverity;
use App\Filament\Platform\Pages\SupportCases;
use App\Models\AuditLog;
use App\Models\PlatformEvent;
use App\Models\SupportCase;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Platform\PlatformDirectory;
use App\Services\Platform\SupportCaseService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Platform\PlatformWorld;

/*
 * Programme Phase 3 (PB-015): a customer issue from report to verified fix — owned, reproduced,
 * resolved with the version that fixed it, verified, closed; every step attributed in the audit the
 * tenant and the platform both see. Diagnostics are notes; a case is never a way into tenant data.
 */
beforeEach(function (): void {
    $this->platform = PlatformWorld::build($this->tenant);
    $this->success = PlatformWorld::operator('success@platform.test', PlatformRole::CustomerSuccess);
    $this->finance = PlatformWorld::operator('finance@platform.test', PlatformRole::Finance);
    Filament::setCurrentPanel('platform');
});

function supportCaseOpen(Tenant $tenant, User $operator, array $overrides = []): SupportCase
{
    return app(SupportCaseService::class)->open([
        'tenant_id' => $tenant->id, 'title' => 'Offer letter PDF is blank', 'module' => SupportModule::Offers->value,
        'severity' => SupportSeverity::High->value, 'reporter' => 'HR lead, Acme', 'description' => 'Every generated offer letter downloads as an empty page.',
        ...$overrides,
    ], $operator);
}

test('a case goes from report to a verified, versioned fix — attributed at every step', function (): void {
    $case = supportCaseOpen($this->tenant, $this->success);
    $service = app(SupportCaseService::class);

    $service->update($case, ['status' => SupportCaseStatus::Investigating->value, 'assigned_to' => $this->platform->support->id, 'diagnostics' => 'Health tab: 3 failed ConvertOfferLetterJob in the last hour.'], 'Took it', $this->platform->support);
    $service->update($case, ['status' => SupportCaseStatus::FixInProgress->value, 'reproduction_steps' => 'Synthetic tenant on staging: upload a DOCX template with a table, issue an offer.'], 'Reproduced on staging', $this->platform->support);

    expect(fn () => $service->update($case, ['status' => SupportCaseStatus::Resolved->value], 'Done?', $this->platform->support))->toThrow(DomainException::class, 'needs its resolution')
        ->and(fn () => $service->close($case, 'Fixed', $this->platform->support))->toThrow(DomainException::class, 'Verify the fix');

    $service->update($case, ['status' => SupportCaseStatus::AwaitingVerification->value, 'resolution' => 'Tables in DOCX templates broke the converter; fixed with a regression test.', 'fix_version' => '2026.10.2'], 'Fix released', $this->platform->support);
    $service->verify($case, 'Customer confirmed a correct PDF', $this->success);
    $closed = $service->close($case, 'Verified with the customer', $this->success);

    expect($closed)->status->toBe(SupportCaseStatus::Closed)->fix_version->toBe('2026.10.2')->verified_by->toBe($this->success->id)->assigned_to->toBe($this->platform->support->id)
        ->and(fn () => $service->update($closed, ['status' => SupportCaseStatus::Open->value], 'Again', $this->success))->toThrow(DomainException::class, 'is closed');

    $audit = AuditLog::query()->withoutTenancy()->where('auditable_type', $case->getMorphClass())->where('auditable_id', $case->id)->orderBy('id')->get();
    expect($audit->pluck('action')->all())->toBe(['support_case_opened', 'support_case_updated', 'support_case_updated', 'support_case_updated', 'support_case_verified', 'support_case_closed'])
        ->and($audit->pluck('actor_kind')->unique()->all())->toBe(['platform'])
        // In the tenant's own stream — its administrators see what support did — and the platform view.
        ->and($audit->pluck('tenant_id')->unique()->all())->toBe([$this->tenant->id])
        ->and(app(PlatformDirectory::class)->recentAudit($this->tenant)->pluck('action')->all())->toContain('support_case_closed')
        ->and(app(PlatformDirectory::class)->supportCaseCounts())->toBe(['open' => 0, 'critical' => 0, 'unassigned' => 0]);
});

test('a question closes without a fix only with the reason; a critical case is raised to the platform', function (): void {
    $question = supportCaseOpen($this->tenant, $this->success, ['severity' => SupportSeverity::Low->value, 'title' => 'How do I add a recruiter?']);
    app(SupportCaseService::class)->close($question, 'Answered: Users → Invite', $this->success, withoutFix: true);

    supportCaseOpen($this->tenant, $this->platform->support, ['severity' => SupportSeverity::Critical->value, 'title' => 'Nobody can sign in']);

    expect($question->fresh()->status)->toBe(SupportCaseStatus::Closed)
        ->and(PlatformEvent::query()->where('type', 'support.case_critical')->sole()->title)->toContain('Nobody can sign in')
        ->and(app(PlatformDirectory::class)->supportCaseCounts())->toBe(['open' => 1, 'critical' => 1, 'unassigned' => 1]);
});

test('only support, customer success, owners and administrators work cases, and only they can be assigned one', function (): void {
    $case = supportCaseOpen($this->tenant, $this->platform->support);

    expect(fn () => supportCaseOpen($this->tenant, $this->finance))->toThrow(DomainException::class, 'platform.support_cases.manage')
        ->and(fn () => app(SupportCaseService::class)->update($case, ['assigned_to' => $this->finance->id], 'Hand over', $this->platform->support))->toThrow(DomainException::class, 'assigned only')
        ->and(fn () => app(SupportCaseService::class)->update($case, ['assigned_to' => $this->platform->identity->adminA->id], 'Customer admin', $this->platform->support))->toThrow(DomainException::class, 'assigned only');

    $this->actingAs($this->finance)->get(SupportCases::getUrl(panel: 'platform'))->assertForbidden();
    $this->actingAs($this->success)->get(SupportCases::getUrl(panel: 'platform'))->assertOk();
});

test('the page opens a case and works it', function (): void {
    $this->actingAs($this->success);

    Livewire::test(SupportCases::class)
        ->callAction(TestAction::make('open')->table(), data: ['tenant_id' => $this->tenant->id, 'title' => 'Careers page slow', 'module' => SupportModule::CareersPortal->value, 'severity' => SupportSeverity::Medium->value, 'description' => 'Takes 8 seconds to load.'])
        ->assertNotified('Case opened');

    $case = SupportCase::query()->sole();
    Livewire::test(SupportCases::class)
        ->callTableAction('progress', $case, ['status' => SupportCaseStatus::Investigating->value, 'severity' => SupportSeverity::Medium->value, 'assigned_to' => $this->success->id, 'note' => 'Looking at it'])
        ->assertNotified('Case updated');

    expect($case->fresh())->status->toBe(SupportCaseStatus::Investigating)->assigned_to->toBe($this->success->id)->tenant_id->toBe($this->tenant->id);
});
