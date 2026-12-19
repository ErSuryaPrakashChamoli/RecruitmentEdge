<?php

use App\Enums\OfferStatus;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Livewire\CommandPalette;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Offer;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Livewire\GlobalSearch;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
});

test('the command palette is rendered on the dashboard', function (): void {
    $user = User::factory()->create();
    $user->assignRole('chro');

    actingAs($user)
        ->get('/admin/acme')
        ->assertSuccessful()
        ->assertSeeLivewire(CommandPalette::class);
});

test('the top-bar search box opens the palette, in place of Filament\'s own global search', function (): void {
    $user = User::factory()->create();
    $user->assignRole('chro');

    actingAs($user)
        ->get('/admin/acme')
        ->assertSuccessful()
        ->assertDontSeeLivewire(GlobalSearch::class)
        ->assertSee('data-command-palette-trigger', false)
        ->assertSee('x-on:click="$dispatch(\'open-command-palette\')"', false)
        ->assertSee('@open-command-palette.window="$wire.open()"', false);
});

test('a chro sees every permission-gated command', function (): void {
    $user = User::factory()->create();
    $user->assignRole('chro');
    actingAs($user);

    $titles = collect(Livewire::test(CommandPalette::class)->set('mode', 'actions')->get('commands'))->pluck('title');

    expect($titles)->toContain('New candidate', 'New requisition', 'Schedule interview', 'Release offer', 'Mark candidate as joined', 'Requisition: approve', 'Invite member');
});

test('a recruiter does not see commands they are not permitted to run', function (): void {
    $user = User::factory()->create();
    $user->assignRole('recruiter');
    actingAs($user);

    $titles = collect(Livewire::test(CommandPalette::class)->set('mode', 'actions')->get('commands'))->pluck('title');

    expect($titles)->toContain('New candidate', 'Move to next stage')
        ->not->toContain('New requisition')
        ->not->toContain('Invite member')
        ->not->toContain('Release offer');
});

test('searching finds a matching candidate, scoped by hierarchy', function (): void {
    $manager = Employee::factory()->create();
    $ownRecruiter = Employee::factory()->reportingTo($manager)->create();
    $outsider = Employee::factory()->create();

    $visibleCandidate = Candidate::factory()->create(['full_name' => 'Visible Palette Candidate']);
    CandidateApplication::factory()->create(['candidate_id' => $visibleCandidate->id, 'recruiter_id' => $ownRecruiter->id]);

    $hiddenCandidate = Candidate::factory()->create(['full_name' => 'Hidden Palette Candidate']);
    CandidateApplication::factory()->create(['candidate_id' => $hiddenCandidate->id, 'recruiter_id' => $outsider->id]);

    $user = User::factory()->create(['employee_id' => $manager->id]);
    $user->assignRole('manager');
    actingAs($user);

    $results = Livewire::test(CommandPalette::class)
        ->set('search', 'Palette Candidate')
        ->get('results');

    $titles = collect($results)->pluck('title');

    expect($titles)->toContain('Visible Palette Candidate')
        ->not->toContain('Hidden Palette Candidate');
});

test('the search URL points to the candidate view page', function (): void {
    $user = User::factory()->create();
    $user->assignRole('chro');
    actingAs($user);

    $candidate = Candidate::factory()->create(['full_name' => 'Findable Person']);
    CandidateApplication::factory()->create(['candidate_id' => $candidate->id]);

    $results = Livewire::test(CommandPalette::class)
        ->set('search', 'Findable Person')
        ->get('results');

    expect(collect($results)->first()['url'])->toBe(CandidateResource::getUrl('view', ['record' => $candidate]));
});

test('searching by a related candidate name finds applications through their relation', function (): void {
    $user = User::factory()->create();
    $user->assignRole('chro');
    actingAs($user);

    $candidate = Candidate::factory()->create(['full_name' => 'Relation Search Person']);
    CandidateApplication::factory()->create(['candidate_id' => $candidate->id]);

    $groups = collect(Livewire::test(CommandPalette::class)->set('search', 'Relation Search')->get('results'))->pluck('group');

    expect($groups)->toContain('Candidates', 'Applications');
});

test('searching finds requisitions and offers, scoped by hierarchy', function (): void {
    $manager = Employee::factory()->create();
    $ownRecruiter = Employee::factory()->reportingTo($manager)->create();
    $outsider = Employee::factory()->create();

    RecruitmentRequisition::factory()->create(['code' => 'REQ-ZQX-VISIBLE', 'manager_id' => $manager->id]);
    RecruitmentRequisition::factory()->create(['code' => 'REQ-ZQX-HIDDEN']);

    Offer::factory()->create([
        'offer_code' => 'OFR-ZQX-VISIBLE',
        'status' => OfferStatus::Draft,
        'candidate_application_id' => CandidateApplication::factory()->create(['recruiter_id' => $ownRecruiter->id])->id,
    ]);
    Offer::factory()->create([
        'offer_code' => 'OFR-ZQX-HIDDEN',
        'status' => OfferStatus::Draft,
        'candidate_application_id' => CandidateApplication::factory()->create(['recruiter_id' => $outsider->id])->id,
    ]);

    $user = User::factory()->create(['employee_id' => $manager->id]);
    $user->assignRole('manager');
    actingAs($user);

    $titles = collect(Livewire::test(CommandPalette::class)->set('search', 'ZQX')->get('results'))->pluck('title')->implode(' | ');

    expect($titles)->toContain('REQ-ZQX-VISIBLE', 'OFR-ZQX-VISIBLE')
        ->not->toContain('REQ-ZQX-HIDDEN')
        ->not->toContain('OFR-ZQX-HIDDEN');
});

test('jump-to navigation lists only the resources and pages the user can access', function (): void {
    $chro = User::factory()->create();
    $chro->assignRole('chro');
    actingAs($chro);

    $chroLabels = collect(Livewire::test(CommandPalette::class)->get('navigation'))->pluck('label');

    expect($chroLabels)->toContain('Audit Logs', 'Recruitment Reports', 'Candidates', 'Dashboard');

    $recruiter = User::factory()->create();
    $recruiter->assignRole('recruiter');
    actingAs($recruiter);

    $recruiterLabels = collect(Livewire::test(CommandPalette::class)->get('navigation'))->pluck('label');

    expect($recruiterLabels)->toContain('Candidates')
        ->not->toContain('Audit Logs');
});

test('jump-to navigation is filtered by the search term', function (): void {
    $user = User::factory()->create();
    $user->assignRole('chro');
    actingAs($user);

    $labels = collect(Livewire::test(CommandPalette::class)->set('search', 'audit')->get('navigation'))->pluck('label');

    expect($labels)->toContain('Audit Logs')
        ->not->toContain('Candidates')
        ->not->toContain('Dashboard');
});

<<<<<<< HEAD
test('searching finds the other globally searchable records too, only where the user has access', function (): void {
    User::factory()->create(['name' => 'Zqx Staffer']);

    $chro = User::factory()->create();
    $chro->assignRole('chro');
    actingAs($chro);

    $results = collect(Livewire::test(CommandPalette::class)->set('search', 'Zqx Staffer')->get('results'));

    expect($results->where('group', 'Users')->pluck('title')->all())->toBe(['Zqx Staffer']);

    $recruiter = User::factory()->create();
    $recruiter->assignRole('recruiter');
    actingAs($recruiter);

    expect(collect(Livewire::test(CommandPalette::class)->set('search', 'Zqx Staffer')->get('results'))->pluck('group')->all())->not->toContain('Users');
=======
/**
 * The titles in one group of what the search shows.
 */
function searchGroup(mixed $palette, string $group): array
{
    return collect($palette->instance()->groups())->firstWhere('key', $group)['items'] ?? [];
}

/**
 * A signed-in person whose own recruiter record is the scope of what they see.
 */
function searchPerson(string $role, ?Employee $employee = null): User
{
    $user = User::factory()->create(['employee_id' => ($employee ?? Employee::factory()->create())->id]);
    $user->assignRole($role);
    actingAs($user);

    return $user;
}

test('the search box is in the top bar and replaces the plain search field', function (): void {
    searchPerson('chro');

    $this->get('/admin/acme')
        ->assertSuccessful()
        ->assertSee('Search candidate or action')
        ->assertSee('command-search-open', false)
        ->assertDontSee('fi-global-search-field', false);
});

test('nothing is searched until the box is opened', function (): void {
    searchPerson('chro');

    Livewire::test(CommandPalette::class)
        ->assertViewHas('groups', [])
        ->call('opened')
        ->assertSee('What do you want to do?')
        ->assertSee('Move to next stage');
});

test('a candidate is found with where they stand and the actions used most', function (): void {
    $user = searchPerson('chro');
    $application = CandidateApplication::factory()->create(['recruiter_id' => $user->employee_id]);
    $application->candidate->update(['full_name' => 'Asha Quickfind']);

    $item = searchGroup(Livewire::test(CommandPalette::class)->call('opened')->set('search', 'quickfind'), 'candidates')[0];

    expect($item['title'])->toBe('Asha Quickfind')
        ->and($item['url'])->toBe(CandidateResource::getUrl('view', ['record' => $application->candidate]))
        ->and($item['subtitle'])->toContain($application->current_stage->label())
        ->and(array_column($item['shortcuts'], 'label'))->toContain('Next stage', 'Schedule interview', 'Add follow-up');
});

test('an action is found by what people call it', function (string $typed, string $expected): void {
    searchPerson('chro');

    $titles = array_column(searchGroup(Livewire::test(CommandPalette::class)->call('opened')->set('search', $typed), 'actions'), 'title');

    expect($titles)->toContain($expected);
})->with([
    ['create candidate', 'New candidate'],
    ['next stage', 'Move to next stage'],
    ['book interview', 'Schedule interview'],
    ['approve requisition', 'Requisition: approve'],
    ['handover', 'Hand over to HumIQ'],
    ['email candidate', 'Send message to candidate'],
    ['import interviewers', 'Import from Excel'],
]);

test('every module action the search offers leads somewhere', function (): void {
    searchPerson('chro');

    $commands = Livewire::test(CommandPalette::class)->instance()->catalog;

    expect(count($commands))->toBeGreaterThan(120);

    foreach ($commands as $id => $command) {
        expect($command['title'])->not->toBeEmpty()
            ->and(filled($command['url']) xor filled($command['pick']))->toBeTrue("{$id} has neither a page nor a record to choose");
    }
});

test('an action that needs a candidate asks which one and opens their page with the action ready', function (): void {
    $user = searchPerson('chro');
    $active = CandidateApplication::factory()->create(['recruiter_id' => $user->employee_id, 'status' => 'active']);
    $rejected = CandidateApplication::factory()->create(['recruiter_id' => $user->employee_id, 'status' => 'rejected']);

    $items = searchGroup(Livewire::test(CommandPalette::class)->call('opened')->call('pick', 'candidate:advanceStage'), 'pick');

    expect(array_column($items, 'title'))->toBe([$active->candidate->full_name])
        ->and($items[0]['url'])->toContain('action=advanceStage')->toContain("actionComponent=application-{$active->id}")
        ->and(array_column(searchGroup(Livewire::test(CommandPalette::class)->call('pick', 'candidate:reactivate'), 'pick'), 'title'))->toBe([$rejected->candidate->full_name]);
});

test('choosing for an action never offers someone outside the person\'s team', function (): void {
    $manager = Employee::factory()->create();
    searchPerson('manager', $manager);
    $mine = CandidateApplication::factory()->create(['recruiter_id' => $manager->id, 'status' => 'active']);
    CandidateApplication::factory()->create(['status' => 'active']);

    foreach (['candidate:addFollowup', 'person:addNote'] as $command) {
        expect(array_column(searchGroup(Livewire::test(CommandPalette::class)->call('pick', $command), 'pick'), 'title'))->toBe([$mine->candidate->full_name]);
    }
});

test('an action on another module asks for its record and lists only those it applies to', function (): void {
    searchPerson('chro');
    $waiting = RecruitmentRequisition::factory()->create(['status' => 'pending_approval']);
    RecruitmentRequisition::factory()->create(['status' => 'closed']);

    $items = searchGroup(Livewire::test(CommandPalette::class)->call('pick', 'row:recruitment-requisitions:approve'), 'pick');

    expect($items)->toHaveCount(1)
        ->and($items[0]['title'])->toContain($waiting->code)
        ->and($items[0]['url'])->toContain('tableAction=approve')->toContain("tableActionRecord={$waiting->id}");
});

test('an action the person is not offered cannot be picked', function (): void {
    searchPerson('recruiter');

    Livewire::test(CommandPalette::class)->call('pick', 'candidate:offerReleaseOffer')->assertSet('picking', null)
        ->call('pick', 'nonsense')->assertSet('picking', null);
>>>>>>> main
});
