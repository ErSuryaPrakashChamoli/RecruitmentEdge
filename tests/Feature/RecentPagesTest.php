<?php

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\RecruitmentReports;
use App\Filament\Resources\AuditLogs\AuditLogResource;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\Departments\DepartmentResource;
use App\Filament\Resources\Interviews\InterviewResource;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\User;
use App\Services\ApplicationAssignmentService;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;
use Tests\Feature\IdentityAccess\IdentityWorld;
use Tests\TestCase;

/**
 * Opens $url as a person does and returns what the menu lists under "Recent", from its first line down.
 *
 * @return array<string, string> link => name
 */
function recentAfterOpening(TestCase $test, string $url): array
{
    Livewire::flushState();

    $page = $test->get($url)->assertOk()->getContent();
    preg_match_all('/<a href="([^"]+)" class="re-recent-item" title="([^"]+)"/', $page, $links);

    return array_combine(array_map(html_entity_decode(...), $links[1]), array_map(html_entity_decode(...), $links[2]));
}

test('recent lists the pages and people opened last, newest first, without the page you are on', function (): void {
    (new RolePermissionSeeder)->run();
    $this->actingAs(User::factory()->create()->assignRole('chro'));
    $candidate = Candidate::factory()->create(['full_name' => 'Meera Joshi']);
    $profile = CandidateResource::getUrl('view', ['record' => $candidate]);

    expect(recentAfterOpening($this, CandidateResource::getUrl()))->toBe([])
        ->and(recentAfterOpening($this, $profile))->toBe([CandidateResource::getUrl() => 'Candidates'])
        ->and(recentAfterOpening($this, RecruitmentReports::getUrl()))->toHaveCount(2)
        ->and(recentAfterOpening($this, CandidateResource::getUrl()))->toBe([
            RecruitmentReports::getUrl() => RecruitmentReports::getNavigationLabel(),
            $profile => CandidateResource::getGlobalSearchResultTitle($candidate),
        ]);
});

test('recent keeps five, and still has them after signing in again', function (): void {
    (new RolePermissionSeeder)->run();
    $user = User::factory()->create()->assignRole('chro');
    $this->actingAs($user);

    foreach ([DepartmentResource::class, CandidateResource::class, CandidateApplicationResource::class, RecruitmentRequisitionResource::class, OfferResource::class, InterviewResource::class] as $resource) {
        recentAfterOpening($this, $resource::getUrl());
    }

    $this->flushSession();
    $this->actingAs($user);

    expect(array_keys(recentAfterOpening($this, Dashboard::getUrl())))->toBe([
        InterviewResource::getUrl(),
        OfferResource::getUrl(),
        RecruitmentRequisitionResource::getUrl(),
        CandidateApplicationResource::getUrl(),
        CandidateResource::getUrl(),
    ]);
});

test('recent no longer names a candidate who left the person\'s reach', function (): void {
    (new RolePermissionSeeder)->run();
    $recruiter = Employee::factory()->create();
    $application = CandidateApplication::factory()->create(['recruiter_id' => $recruiter->id]);
    $this->actingAs(User::factory()->create(['employee_id' => $recruiter->id])->assignRole('recruiter'));
    $profile = CandidateResource::getUrl('view', ['record' => $application->candidate_id]);

    recentAfterOpening($this, $profile);
    expect(recentAfterOpening($this, Dashboard::getUrl()))->toHaveKey($profile);

    app(ApplicationAssignmentService::class)->reassignRecruiter($application, Employee::factory()->create(), User::factory()->create()->assignRole('chro'), 'Handed over');

    expect(recentAfterOpening($this, Dashboard::getUrl()))->toBe([]);
});

test('recent drops a page the person may no longer open', function (): void {
    (new RolePermissionSeeder)->run();
    $user = User::factory()->create()->assignRole('chro');
    $this->actingAs($user);

    recentAfterOpening($this, AuditLogResource::getUrl());
    expect(recentAfterOpening($this, Dashboard::getUrl()))->toHaveKey(AuditLogResource::getUrl());

    $user->syncRoles(['recruiter']);

    expect(recentAfterOpening($this, Dashboard::getUrl()))->toBe([]);
});

test('each organisation has its own recent list', function (): void {
    $world = IdentityWorld::build($this->tenant);
    $this->actingAs($world->personA);

    recentAfterOpening($this, '/admin/acme/candidates');

    expect(recentAfterOpening($this, '/admin/beta'))->toBe([])
        ->and(recentAfterOpening($this, '/admin/acme'))->toContain('Candidates');
});
