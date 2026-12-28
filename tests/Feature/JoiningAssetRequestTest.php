<?php

use App\Enums\AssetRequestStatus;
use App\Enums\CandidateStage;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Enums\SeparationReason;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\EmployeeAssets;
use App\Filament\Pages\UpcomingJoiners;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\CandidateJoinings\Pages\EditCandidateJoining;
use App\Filament\Resources\CandidateJoinings\Pages\ListCandidateJoinings;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\JoiningAssetRequests\JoiningAssetRequestResource;
use App\Filament\Resources\JoiningAssetRequests\Pages\ListJoiningAssetRequests;
use App\Filament\Resources\JoiningAssetRequests\Pages\ViewJoiningAssetRequest;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Widgets\JoinerAssetsOverview;
use App\Mail\StaffNoticeMail;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateJoining;
use App\Models\Employee;
use App\Models\HireSeparation;
use App\Models\HumiqCatalogue;
use App\Models\JoiningAssetRequest;
use App\Models\RecruitmentRejectionReason;
use App\Models\Role;
use App\Models\User;
use App\Services\CandidateJoiningService;
use App\Services\HireSeparationService;
use App\Services\OfferService;
use App\Services\StageTransitionService;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Api\HumiqWorld;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

/*
 * Owner's requirement (2026-12-22, decided 2026-12-23): the asset team signs in to see who joins when, in which team,
 * and what they need, and says when the assets are ready or why not and by when. The recruiter asks for the assets once
 * the offer is accepted; Mark Joined waits for them unless someone who may let a candidate go ahead gives the reason.
 * A joiner who will not join has the request revoked, and the asset team is told to take back what was given. When a
 * joiner leaves, raised in RMS or in HumIQ, the asset team is told again, with the last working day and the reason.
 */
beforeEach(function (): void {
    joiningStepsDone();
    $this->travelTo(Carbon::parse('2026-12-14T09:00:00Z'));
    $this->seed(RolePermissionSeeder::class);
});

/**
 * A confirmed joining on 19 Dec 2026 (in five days), unless $joining says otherwise, followed by a recruiter who reports
 * to a manager.
 *
 * @param  array<string, string>  $contact
 * @param  array<string, mixed>  $joining
 * @return array{joining: CandidateJoining, recruiter: User, manager: User}
 */
function assetJoining(string $name = 'Asha Rao', array $contact = ['mobile' => '9876501234', 'email' => 'asha.rao@example.com'], array $joining = []): array
{
    $manager = Employee::factory()->create();
    $recruiter = Employee::factory()->reportingTo($manager)->create();
    $candidate = Candidate::factory()->create(['full_name' => $name, ...$contact]);
    $application = CandidateApplication::factory()->create([
        'candidate_id' => $candidate->id,
        'recruiter_id' => $recruiter->id,
        'current_stage' => CandidateStage::JoiningConfirmed,
    ]);
    $joining = CandidateJoining::factory()->withAcceptedOffer()->create([
        'candidate_application_id' => $application->id,
        'status' => JoiningStatus::Confirmed,
        'expected_doj' => '2026-12-19',
        ...$joining,
    ]);

    return [
        'joining' => $joining,
        'recruiter' => User::factory()->create(['employee_id' => $recruiter->id])->assignRole('recruiter'),
        'manager' => User::factory()->create(['employee_id' => $manager->id])->assignRole('manager'),
    ];
}

function assetTeamMember(): User
{
    return User::factory()->create()->assignRole('Asset Team');
}

function assetRequestFor(CandidateJoining $joining, array $attributes = []): JoiningAssetRequest
{
    return JoiningAssetRequest::factory()->create(['candidate_joining_id' => $joining->id, ...$attributes]);
}

test('the recruiter asks for the assets and the asset team is told by email, without the pay or the candidate\'s contact details', function (): void {
    ['joining' => $joining, 'recruiter' => $recruiter] = assetJoining();
    $assetTeam = assetTeamMember();
    $chro = User::factory()->create()->assignRole('chro');
    Mail::fake();
    $undoRepeaterFake = Repeater::fake();
    actingAs($recruiter);

    Livewire::test(ListCandidateJoinings::class)
        ->callAction(TestAction::make('askForAssets')->table($joining), data: [
            'items' => [['asset' => 'laptop', 'details' => 'i5, 16 GB'], ['asset' => 'email_account', 'details' => null]],
            'notes' => 'First day at the Noida office',
        ])
        ->assertHasNoFormErrors()
        ->assertNotified('The asset team has been asked');
    $undoRepeaterFake();

    $request = JoiningAssetRequest::query()->sole();
    $notice = bellOf($assetTeam)['Assets to prepare for a new joiner'] ?? '';

    expect($request)
        ->candidate_joining_id->toBe($joining->id)
        ->status->toBe(AssetRequestStatus::Requested)
        ->requested_by->toBe($recruiter->id)
        ->notes->toBe('First day at the Noida office')
        ->and($request->itemLines())->toBe(['Laptop (i5, 16 GB)', 'Email account']);
    expect($notice)->toStartWith('Asha Rao joins')->toContain('on 19 Dec 2026')->toEndWith('Asked for: Laptop and Email account.');
    expect(str_contains($notice, '9876501234') || str_contains($notice, 'asha.rao@example.com'))->toBeFalse('the notice shows the candidate\'s contact details');
    expect(bellOf($chro))->toBe([]);
    Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $mail): bool => $mail->hasTo($assetTeam->email));
});

test('the asset team sees the joiners and their asset requests, never the joinings, candidates or offers themselves', function (): void {
    ['joining' => $joining] = assetJoining();
    $request = assetRequestFor($joining);
    actingAs(assetTeamMember());

    get(JoiningAssetRequestResource::getUrl('index'))->assertOk()->assertSee('Asha Rao')->assertSee('Laptop and Email account');
    get(JoiningAssetRequestResource::getUrl('view', ['record' => $request]))->assertOk()
        ->assertSee('Asha Rao')
        ->assertDontSee('9876501234')
        ->assertDontSee('asha.rao@example.com');
    get(Dashboard::getUrl())->assertOk()->assertSee('Assets to prepare');
    get(CandidateJoiningResource::getUrl('index'))->assertForbidden();
    get(CandidateResource::getUrl('index'))->assertForbidden();
    get(OfferResource::getUrl('index'))->assertForbidden();
});

test('a recruiter sees the asset requests of joinings in their own team only, and cannot answer them', function (): void {
    ['joining' => $joining, 'recruiter' => $recruiter] = assetJoining();
    ['joining' => $otherJoining] = assetJoining('Ravi Kumar', []);
    $own = assetRequestFor($joining);
    $other = assetRequestFor($otherJoining);
    $assetTeam = assetTeamMember();

    expect(JoiningAssetRequest::query()->visibleTo($recruiter)->pluck('id')->all())->toBe([$own->id])
        ->and(JoiningAssetRequest::query()->visibleTo($assetTeam)->pluck('id')->sort()->values()->all())->toBe([$own->id, $other->id])
        ->and($recruiter->can('view', $other))->toBeFalse()
        ->and($recruiter->can('prepare', $own))->toBeFalse()
        ->and($assetTeam->can('prepare', $own))->toBeTrue();

    actingAs($recruiter);
    get(JoiningAssetRequestResource::getUrl('view', ['record' => $other]))->assertNotFound();
});

test('the asset team marks the assets ready with what it gave, the recruiter is told and may mark the person joined', function (): void {
    ['joining' => $joining, 'recruiter' => $recruiter] = assetJoining();
    $request = assetRequestFor($joining);
    $assetTeam = assetTeamMember();
    $undoRepeaterFake = Repeater::fake();
    actingAs($assetTeam);

    Livewire::test(ViewJoiningAssetRequest::class, ['record' => $request->getRouteKey()])
        ->callAction('assetsReady', data: ['allocated' => [['given' => 'Dell Latitude 5420, SN 4411'], ['given' => 'asha.rao@company.example']], 'note' => 'Collect them at desk 4.'])
        ->assertHasNoFormErrors()
        ->assertNotified('Marked ready');
    $undoRepeaterFake();

    expect($request->refresh())
        ->status->toBe(AssetRequestStatus::Ready)
        ->answered_by->toBe($assetTeam->id)
        ->answer_note->toBe('Collect them at desk 4.')
        ->and($request->itemLines())->toBe(['Laptop — given: Dell Latitude 5420, SN 4411', 'Email account — given: asha.rao@company.example']);
    expect(bellOf($recruiter)['Assets ready'] ?? null)->toBe("The asset team has Asha Rao's assets ready for 19 Dec 2026. You can complete the joining.");

    actingAs($recruiter);
    Livewire::test(ListCandidateJoinings::class)->callAction(TestAction::make('markJoined')->table($joining))->assertNotified('Candidate marked as joined');

    expect($joining->refresh()->status)->toBe(JoiningStatus::Joined);
});

test('Mark Joined is not there for the recruiter while the asset team has not said the assets are ready', function (AssetRequestStatus $status): void {
    ['joining' => $joining, 'recruiter' => $recruiter] = assetJoining();
    assetRequestFor($joining, ['status' => $status, 'not_ready_reason' => 'The laptop is on its way.', 'ready_expected_on' => '2026-12-21']);
    actingAs($recruiter);

    Livewire::test(ListCandidateJoinings::class)
        ->assertActionHidden(TestAction::make('markJoined')->table($joining));

    expect(fn () => app(CandidateJoiningService::class)->markJoined($joining, now(), $recruiter->employee))->toThrow(DomainException::class)
        ->and($joining->refresh()->status)->toBe(JoiningStatus::Confirmed);
})->with([AssetRequestStatus::Requested, AssetRequestStatus::NotReady]);

test('someone who may let a candidate go ahead marks the person joined before the assets are ready, with the reason', function (): void {
    ['joining' => $joining, 'manager' => $manager] = assetJoining();
    $request = assetRequestFor($joining);
    $assetTeam = assetTeamMember();
    actingAs($manager);

    Livewire::test(ListCandidateJoinings::class)
        ->callAction(TestAction::make('markJoined')->table($joining), data: ['assets_go_ahead' => ''])
        ->assertHasFormErrors(['assets_go_ahead' => 'required']);
    expect($joining->refresh()->status)->toBe(JoiningStatus::Confirmed);

    Livewire::test(ListCandidateJoinings::class)
        ->callAction(TestAction::make('markJoined')->table($joining), data: ['assets_go_ahead' => 'The client visit on day one cannot wait.'])
        ->assertNotified('Candidate marked as joined');

    expect($joining->refresh()->status)->toBe(JoiningStatus::Joined)
        ->and($request->refresh())
        ->status->toBe(AssetRequestStatus::Requested)
        ->go_ahead_by->toBe($manager->id)
        ->go_ahead_reason->toBe('The client visit on day one cannot wait.');
    expect(bellOf($assetTeam)['Joining before the assets are ready'] ?? '')
        ->toContain('The client visit on day one cannot wait.')
        ->toEndWith('The assets are still needed.');
});

test('an answer of "not ready" names the reason and the date, and goes by email only when the date is after the joining', function (string $readyBy, bool $byEmail): void {
    ['joining' => $joining, 'recruiter' => $recruiter] = assetJoining();
    $request = assetRequestFor($joining);
    Mail::fake();
    actingAs(assetTeamMember());

    Livewire::test(ViewJoiningAssetRequest::class, ['record' => $request->getRouteKey()])
        ->callAction('assetsNotReady', data: ['reason' => '', 'ready_by' => null])
        ->assertHasFormErrors(['reason' => 'required', 'ready_by' => 'required']);
    expect($request->refresh()->status)->toBe(AssetRequestStatus::Requested);

    Livewire::test(ViewJoiningAssetRequest::class, ['record' => $request->getRouteKey()])
        ->callAction('assetsNotReady', data: ['reason' => 'The laptops arrive from the vendor on Monday.', 'ready_by' => $readyBy])
        ->assertHasNoFormErrors();

    expect($request->refresh())
        ->status->toBe(AssetRequestStatus::NotReady)
        ->ready_expected_on->toDateString()->toBe($readyBy)
        ->and(bellOf($recruiter)['Assets not ready yet'] ?? '')->toContain('The laptops arrive from the vendor on Monday.');
    expect(Mail::queued(StaffNoticeMail::class, fn (StaffNoticeMail $mail): bool => $mail->hasTo($recruiter->email))->isNotEmpty())->toBe($byEmail);
})->with([
    'before the joining' => ['2026-12-18', false],
    'after the joining' => ['2026-12-21', true],
]);

test('a joiner who will not join has the request revoked and the asset team told to take back what was given', function (Closure $endJoining, string $why): void {
    ['joining' => $joining] = assetJoining();
    $request = assetRequestFor($joining, ['status' => AssetRequestStatus::Ready]);
    $assetTeam = assetTeamMember();
    $reason = RecruitmentRejectionReason::factory()->create(['name' => 'Took a counter offer']);
    Mail::fake();

    $endJoining($joining, $reason);

    $notice = bellOf($assetTeam)['New joiner not joining: request revoked'] ?? '';

    expect($request->refresh())->status->toBe(AssetRequestStatus::Revoked)->revoked_reason->toBe($why);
    expect($notice)->toBe("Asha Rao will not join after all ({$why}). Stop preparing their assets and take back anything already given.");
    Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $mail): bool => $mail->hasTo($assetTeam->email));
})->with([
    'no-show' => [fn (CandidateJoining $joining, RecruitmentRejectionReason $reason) => app(CandidateJoiningService::class)->markNoShow($joining, $reason), 'did not come on the joining day'],
    'dropout' => [fn (CandidateJoining $joining, RecruitmentRejectionReason $reason) => app(CandidateJoiningService::class)->markDropout($joining, $reason), 'dropped out before joining'],
    'cancelled' => [fn (CandidateJoining $joining) => app(CandidateJoiningService::class)->cancel($joining, 'Position put on hold'), 'the joining was cancelled'],
    'application dropout' => [fn (CandidateJoining $joining, RecruitmentRejectionReason $reason) => app(StageTransitionService::class)->dropout($joining->candidateApplication, $reason), 'dropped out before joining'],
]);

test('a moved joining date reaches the asset team', function (): void {
    ['joining' => $joining, 'recruiter' => $recruiter] = assetJoining();
    assetRequestFor($joining);
    $assetTeam = assetTeamMember();
    actingAs($recruiter);

    Livewire::test(EditCandidateJoining::class, ['record' => $joining->getRouteKey()])
        ->fillForm(['expected_doj' => '2026-12-22'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(bellOf($assetTeam)['Joining date changed'] ?? null)->toBe('Asha Rao now joins on 22 Dec 2026. Please have the assets ready by then.');
});

test('the asset team is reminded each day as a joining comes close, and once when its own date has passed', function (): void {
    ['joining' => $soon] = assetJoining();
    $soon->forceFill(['expected_doj' => '2026-12-16'])->saveQuietly();
    ['joining' => $later] = assetJoining('Ravi Kumar', []);
    $later->forceFill(['expected_doj' => '2026-12-28'])->saveQuietly();
    assetRequestFor($soon);
    assetRequestFor($later, ['status' => AssetRequestStatus::NotReady, 'ready_expected_on' => '2026-12-13']);
    $assetTeam = assetTeamMember();
    $count = fn (string $title): int => $assetTeam->notifications()->where('data->title', 'like', "%] {$title}")->count();

    Artisan::call('notifications:dispatch-alerts');

    expect(bellOf($assetTeam)['Assets still to prepare'] ?? null)->toBe('Asha Rao joins in 2 days (16 Dec 2026) and the assets are not ready yet: Laptop and Email account.')
        ->and(bellOf($assetTeam)['Assets past the date you gave'] ?? null)->toBe("You expected to have Ravi Kumar's assets ready by 13 Dec 2026. Say they are ready, or give a new date.");

    $this->travelTo(Carbon::parse('2026-12-15T09:00:00Z'));
    Artisan::call('notifications:dispatch-alerts');

    expect($count('Assets still to prepare'))->toBe(2)
        ->and($count('Assets past the date you gave'))->toBe(1);
});

test('every organisation gets an Asset Team role with only the asset permission, and a role of that name its administrator made is kept as it is', function (): void {
    $migration = require database_path('migrations/2026_12_23_110001_add_asset_team_role.php');
    Role::query()->where('key', 'asset_team')->delete();
    Role::byKeyOrFail('chro')->revokePermissionTo('assets.prepare');

    $migration->up();
    $migration->up();

    $role = Role::byKeyOrFail('asset_team');
    expect($role->name)->toBe('Asset Team')
        ->and($role->permissions->pluck('name')->all())->toBe(['assets.prepare'])
        ->and(Role::query()->where('name', 'Asset Team')->count())->toBe(1)
        ->and(Role::byKeyOrFail('chro')->hasPermissionTo('assets.prepare'))->toBeTrue();

    $role->delete();
    Role::findOrCreate('Asset Team')->givePermissionTo('joining.confirm');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $migration->up();

    expect(Role::byKey('asset_team'))->toBeNull()
        ->and(Role::query()->where('name', 'Asset Team')->sole()->permissions->pluck('name')->all())->toBe(['joining.confirm']);
});

/**
 * The joiner left on 12 Dec 2026 and the asset team had given them a laptop and an ID card.
 *
 * @return array{joining: CandidateJoining, recruiter: User, request: JoiningAssetRequest}
 */
function assetLeaver(): array
{
    ['joining' => $joining, 'recruiter' => $recruiter] = assetJoining(joining: ['status' => JoiningStatus::Joined, 'expected_doj' => '2026-12-01', 'actual_doj' => '2026-12-01']);
    $request = assetRequestFor($joining, ['status' => AssetRequestStatus::Ready, 'items' => [
        ['asset' => 'laptop', 'details' => null, 'allocated' => 'Dell Latitude 5420, SN 4411'],
        ['asset' => 'id_card', 'details' => null, 'allocated' => null],
    ]]);

    return ['joining' => $joining, 'recruiter' => $recruiter, 'request' => $request];
}

function assetSeparationOf(CandidateJoining $joining, User $by): HireSeparation
{
    return app(HireSeparationService::class)->raise($joining, $by, ['last_working_day' => '2026-12-12', 'reason' => SeparationReason::Resignation->value, 'remarks' => 'Moved to another city for family reasons.']);
}

test('a joiner who leaves is told to the asset team with the last working day, the reason and what to collect, never the remarks', function (): void {
    ['joining' => $joining, 'recruiter' => $recruiter, 'request' => $request] = assetLeaver();
    $assetTeam = assetTeamMember();
    Mail::fake();

    assetSeparationOf($joining, $recruiter);

    expect(bellOf($assetTeam)['Joiner leaving: collect their assets'] ?? null)
        ->toBe('Asha Rao left on 12 Dec 2026 (Resignation). Separation: Recorded in RMS. Collect what was given: Laptop — given: Dell Latitude 5420, SN 4411; ID card.');
    Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $mail): bool => $mail->hasTo($assetTeam->email));

    actingAs($assetTeam);
    get(JoiningAssetRequestResource::getUrl('view', ['record' => $request]))->assertOk()
        ->assertSeeInOrder(['Leaving', 'Recorded in RMS', 'Resignation', 'Dec 12, 2026'])
        ->assertDontSee('Moved to another city for family reasons.');
    Livewire::test(ListJoiningAssetRequests::class)->set('activeTab', 'leaving')->assertCanSeeTableRecords([$request]);
});

test('a leaver with no assets recorded in RMS is still told to the asset team, and listed under Leaving', function (bool $withRevokedRequest): void {
    ['joining' => $joining, 'recruiter' => $recruiter] = assetJoining(joining: ['status' => JoiningStatus::Joined, 'expected_doj' => '2026-12-01', 'actual_doj' => '2026-12-01']);
    $withRevokedRequest ? assetRequestFor($joining, ['status' => AssetRequestStatus::Revoked]) : null;
    $assetTeam = assetTeamMember();

    app(HireSeparationService::class)->raise($joining, $recruiter, ['last_working_day' => '2026-12-14', 'reason' => SeparationReason::Resignation->value]);

    expect(bellOf($assetTeam)['Joiner leaving: collect their assets'] ?? null)
        ->toBe('Asha Rao leaves on 14 Dec 2026 (Resignation). Separation: Recorded in RMS. No assets were handed over through RMS: collect whatever they hold.')
        ->and(bellLinkOf($assetTeam, 'Joiner leaving: collect their assets'))->toBe(EmployeeAssets::getUrl(['tab' => EmployeeAssets::LEAVING]));

    actingAs($assetTeam);
    Livewire::test(EmployeeAssets::class)->set('activeTab', EmployeeAssets::LEAVING)
        ->assertCanSeeTableRecords([$joining])
        ->assertTableColumnFormattedStateSet('exit_date', 'Dec 14, 2026', $joining);
})->with(['no request' => [false], 'revoked request' => [true]]);

test('a separation withdrawn tells the asset team that the person stays', function (): void {
    ['joining' => $joining, 'recruiter' => $recruiter, 'request' => $request] = assetLeaver();
    $assetTeam = assetTeamMember();
    $separation = assetSeparationOf($joining, $recruiter);

    app(HireSeparationService::class)->withdraw($separation, $recruiter, 'Raised for the wrong person.');

    expect(bellOf($assetTeam)['Joiner stays: separation called off'] ?? null)->toBe('Asha Rao stays: the separation was withdrawn. Leave their assets with them.');

    actingAs($assetTeam);
    Livewire::test(ListJoiningAssetRequests::class)->set('activeTab', 'leaving')->assertCanNotSeeTableRecords([$request]);
});

test('an exit raised in HumIQ reaches the asset team, and so does a last working day HumIQ moves', function (): void {
    $humiq = HumiqWorld::build($this->tenant);
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    $offer = app(OfferService::class)->moveTo($humiq->release(HumiqWorld::offer())->fresh(), OfferStatus::Accepted, $humiq->releaser);
    HumiqWorld::webhook($humiq->connection, 'employee.created', HumiqWorld::employeeCreated($offer), 'dlv_created')->assertStatus(202);
    HumiqWorld::webhook($humiq->connection, 'employee.joined', ['employee_id' => 'hq_emp_42', 'employee_code' => 'EMP-0042', 'effective_date' => '2026-12-08'], 'dlv_joined')->assertStatus(202);
    $joining = CandidateJoining::query()->where('offer_id', $offer->id)->sole();
    assetRequestFor($joining, ['status' => AssetRequestStatus::Ready]);
    $assetTeam = assetTeamMember();

    $exit = fn (string $event, string $lastDay, string $delivery, string $at) => HumiqWorld::webhook($humiq->connection, $event, [
        'employee_id' => 'hq_emp_42', 'employee_code' => 'EMP-0042',
        'separation' => ['exit_number' => 'EX-2026-0007', 'type' => 'resignation', 'status' => 'notice', 'last_working_day' => $lastDay, 'rms_reference' => null],
    ], $delivery, occurredAt: $at)->assertStatus(202);
    $name = $joining->candidateApplication->candidate->full_name;

    $exit('employee.separation_started', '2026-12-20', 'dlv_started', '2026-12-14T08:00:00+00:00');
    $exit('employee.separation_date_changed', '2026-12-26', 'dlv_moved', '2026-12-14T08:20:00+00:00');

    expect(bellOf($assetTeam)['Joiner leaving: collect their assets'] ?? null)
        ->toBe("{$name} (EMP-0042) leaves on 20 Dec 2026 (Resignation). Separation: Exit under way in HumIQ. Collect what was given: Laptop; Email account.")
        ->and(bellOf($assetTeam)['Last working day changed'] ?? null)->toBe("{$name} (EMP-0042)'s last working day moved from 20 Dec 2026 to 26 Dec 2026. Collect their assets by then.");
});

test('the asset team sees everybody due to join, asked for or not, with their team, department and manager', function (): void {
    $humiq = HumiqWorld::build($this->tenant);
    HumiqCatalogue::factory()->create(['integration_connection_id' => $humiq->connection->id]);
    $manager = Employee::factory()->create(['first_name' => 'Neha', 'last_name' => 'Kapoor']);
    ['joining' => $asked] = assetJoining(joining: ['humiq_position' => ['team' => 'PLAT'], 'reporting_manager_id' => $manager->id]);
    ['joining' => $notAsked] = assetJoining('Ravi Kumar', ['mobile' => '9876501235', 'email' => 'ravi.kumar@example.com'], ['expected_doj' => '2026-12-30']);
    ['joining' => $joined] = assetJoining('Meera Iyer', ['mobile' => '9876501236', 'email' => 'meera.iyer@example.com'], ['status' => JoiningStatus::Joined, 'actual_doj' => '2026-12-01']);
    ['joining' => $noShow] = assetJoining('Kabir Singh', ['mobile' => '9876501237', 'email' => 'kabir.singh@example.com'], ['status' => JoiningStatus::NoShow]);
    assetRequestFor($asked);
    actingAs(assetTeamMember());

    Livewire::test(UpcomingJoiners::class)
        ->assertCanSeeTableRecords([$notAsked, $asked])
        ->assertCanNotSeeTableRecords([$joined, $noShow])
        ->assertTableColumnStateSet('humiq_team', 'Platform', $asked)
        ->assertTableColumnStateSet('department', $asked->candidateApplication->requisition->department->name, $asked)
        ->assertTableColumnStateSet('reports_to', 'Neha Kapoor', $asked)
        ->assertTableColumnStateSet('asset_status', 'Waiting for the asset team', $asked)
        ->assertTableColumnStateSet('asset_status', 'Not asked yet', $notAsked)
        ->set('activeTab', 'next_7_days')->assertCanSeeTableRecords([$asked])->assertCanNotSeeTableRecords([$notAsked])
        ->set('activeTab', 'not_asked')->assertCanSeeTableRecords([$notAsked])->assertCanNotSeeTableRecords([$asked]);

    get(UpcomingJoiners::getUrl())->assertOk()->assertSee(['Asha Rao', 'Ravi Kumar'])->assertDontSee(['9876501234', 'asha.rao@example.com']);
    Livewire::test(JoinerAssetsOverview::class)->assertSee('Joining in the next 7 days')->assertDontSee('with no assets asked for yet');
});

test('Upcoming Joiners and Employee Assets open for the asset team only', function (): void {
    ['recruiter' => $recruiter] = assetJoining();

    actingAs($recruiter);
    get(UpcomingJoiners::getUrl())->assertForbidden();
    get(EmployeeAssets::getUrl())->assertForbidden();

    actingAs(assetTeamMember());
    get(UpcomingJoiners::getUrl())->assertOk();
    get(EmployeeAssets::getUrl())->assertOk();
});

test('Employee Assets lists who holds what, with the employee ID, official email and kind of asset', function (): void {
    ['joining' => $holder, 'request' => $request] = assetLeaver();
    $request->update(['official_email' => 'asha.rao@acme.test', 'items' => [
        ['asset' => 'laptop', 'details' => null, 'allocated' => 'Dell Latitude 5420, SN 4411'],
        ['asset' => 'email_account', 'details' => null, 'allocated' => null],
    ]]);
    Employee::factory()->create(['candidate_id' => $holder->candidateApplication->candidate_id, 'employee_code' => 'EMP-0101']);
    ['joining' => $nothingGiven] = assetJoining('Ravi Kumar', ['mobile' => '9876501235', 'email' => 'ravi.kumar@example.com'], ['status' => JoiningStatus::Joined, 'actual_doj' => '2026-12-02']);
    ['joining' => $upcoming] = assetJoining('Meera Iyer', ['mobile' => '9876501236', 'email' => 'meera.iyer@example.com']);
    assetRequestFor($upcoming);
    actingAs(assetTeamMember());

    Livewire::test(EmployeeAssets::class)
        ->assertCanSeeTableRecords([$holder])
        ->assertCanNotSeeTableRecords([$nothingGiven, $upcoming])
        ->assertTableColumnStateSet('employee_code', 'EMP-0101', $holder)
        ->assertTableColumnStateSet('assetRequest.official_email', 'asha.rao@acme.test', $holder)
        ->assertTableColumnStateSet('assets_given', ['Laptop — given: Dell Latitude 5420, SN 4411', 'Email account'], $holder)
        ->assertTableColumnStateSet('asset_category', ['IT equipment', 'Accounts'], $holder)
        ->searchTable('EMP-0101')->assertCanSeeTableRecords([$holder])
        ->searchTable('')->set('activeTab', 'all')->assertCanSeeTableRecords([$holder, $nothingGiven])->assertCanNotSeeTableRecords([$upcoming]);
});

test('the asset team records the official email with the assets, and later puts right what was given, telling nobody', function (): void {
    ['joining' => $joining, 'recruiter' => $recruiter] = assetJoining();
    $request = assetRequestFor($joining);
    $undoRepeaterFake = Repeater::fake();
    actingAs(assetTeamMember());

    Livewire::test(ListJoiningAssetRequests::class)
        ->callAction(TestAction::make('assetsReady')->table($request), data: ['allocated' => [['given' => 'Dell 5420'], ['given' => null]], 'official_email' => 'not an address'])
        ->assertHasFormErrors(['official_email']);
    Livewire::test(ListJoiningAssetRequests::class)
        ->callAction(TestAction::make('assetsReady')->table($request), data: ['allocated' => [['given' => 'Dell 5420'], ['given' => null]], 'official_email' => 'Asha.Rao@Acme.test'])
        ->assertHasNoFormErrors();
    $toldBefore = count(bellOf($recruiter));
    Livewire::test(ViewJoiningAssetRequest::class, ['record' => $request->getRouteKey()])
        ->callAction('updateHandover', data: ['allocated' => [['given' => 'Dell 5420, SN 4411'], ['given' => 'asha.rao@acme.test']], 'official_email' => 'asha.rao@acme.test'])
        ->assertHasNoFormErrors()
        ->assertNotified('Saved');
    $undoRepeaterFake();

    expect($request->fresh())
        ->status->toBe(AssetRequestStatus::Ready)
        ->official_email->toBe('asha.rao@acme.test')
        ->and($request->fresh()->itemLines())->toBe(['Laptop — given: Dell 5420, SN 4411', 'Email account — given: asha.rao@acme.test'])
        ->and(bellOf($recruiter))->toHaveCount($toldBefore);
});

test('the asset team sees the photo of a person joining, never the other files of their information form', function (): void {
    ['joining' => $joining] = assetJoining();
    ['joining' => $dropped] = assetJoining('Ravi Kumar', ['mobile' => '9876501235', 'email' => 'ravi.kumar@example.com'], ['status' => JoiningStatus::NoShow]);
    $store = fn (string $name): string => UploadedFile::fake()->image($name)->store("tenants/{$this->tenant->id}/information-sheets/assets", 'local');
    $sheet = CandidateInformationSheet::factory()->received()->create(['candidate_id' => $joining->candidateApplication->candidate_id, 'photo_path' => $store('photo.jpg'), 'signature_path' => $store('signature.png')]);
    $droppedSheet = CandidateInformationSheet::factory()->received()->create(['candidate_id' => $dropped->candidateApplication->candidate_id, 'photo_path' => $store('photo.jpg')]);
    $url = fn (string $path): string => Storage::disk('local')->temporaryUrl($path, now()->addMinutes(5));
    actingAs(assetTeamMember());

    get(UpcomingJoiners::getUrl())->assertOk()->assertSeeHtml('alt="Photo of Asha Rao"');
    get($url($sheet->photo_path))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    get($url($sheet->signature_path))->assertNotFound();
    get($url($droppedSheet->photo_path))->assertNotFound();
});
