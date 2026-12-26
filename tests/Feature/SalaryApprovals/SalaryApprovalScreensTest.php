<?php

use App\Enums\CandidateStage;
use App\Enums\OfferStatus;
use App\Enums\SalaryApprovalStatus;
use App\Filament\Pages\SalaryApprovalLevelsPage;
use App\Filament\Resources\CandidateApplications\Pages\ListCandidateApplications;
use App\Filament\Resources\Offers\Pages\CreateOffer;
use App\Filament\Resources\Offers\Pages\EditOffer;
use App\Filament\Resources\Offers\Pages\ListOffers;
use App\Filament\Resources\SalaryApprovals\Pages\ListSalaryApprovals;
use App\Filament\Resources\SalaryApprovals\Pages\ViewSalaryApproval;
use App\Filament\Resources\SalaryApprovals\SalaryApprovalResource;
use App\Filament\Support\CommandCatalog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Offer;
use App\Models\SalaryApproval;
use App\Models\SalaryApprovalLevel;
use App\Models\SalaryStructure;
use App\Services\OfferService;
use App\Services\SalaryApprovals\SalaryApprovalService;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

beforeEach(function (): void {
    salaryDocumentsOnFile();
    $this->seed(RolePermissionSeeder::class);

    $this->chro = staffMember('chro');
    $this->manager = staffMember('manager', $this->chro);
    $this->recruiter = staffMember('recruiter', $this->manager);
    // Approves salaries and has nothing else to do here.
    $this->finance = staffMember('employee');

    SalaryStructure::factory()->default()->create(['name' => 'Standard']);
    $this->mumbai = Location::factory()->create(['state' => 'Maharashtra', 'country' => 'India']);
    $this->application = CandidateApplication::factory()->create([
        'candidate_id' => Candidate::factory()->create(['full_name' => 'Asha Verma', 'email' => 'asha@example.test'])->id,
        'current_stage' => CandidateStage::Selected,
        'recruiter_id' => $this->recruiter->employee_id,
    ]);
    // Somebody who has worked before: their salary goes for approval with proof of what they earn now.
    CandidateDocument::factory()->payProof($this->application->candidate)->create();
});

function levelsOfManagerAndFinance(): void
{
    SalaryApprovalLevel::factory()->create(['name' => 'Reporting manager']);
    SalaryApprovalLevel::factory()->people(test()->finance)->create(['name' => 'Finance desk']);
}

function salaryOnItsWay(): SalaryApproval
{
    return app(OfferService::class)->propose([
        'offer_code' => 'OFR-1',
        'candidate_application_id' => test()->application->id,
        'designation_id' => test()->application->requisition->designation_id,
        'location_id' => test()->mumbai->id,
        'offer_date' => now()->toDateString(),
        'offer_expiry' => now()->addMonth()->toDateString(),
        'expected_joining_date' => now()->addWeeks(3)->toDateString(),
        'offered_ctc' => 600000,
    ], test()->recruiter, 'Earns 5 lakh now')->latestSalaryApproval();
}

function approvedInOneGo(SalaryApproval $approval): SalaryApproval
{
    foreach ([test()->manager, test()->finance] as $approver) {
        app(SalaryApprovalService::class)->approve($approval->refresh()->currentStep(), $approver);
    }

    return $approval->refresh();
}

test('the administrator says who approves salaries, how many levels there are and in which order', function (): void {
    $undo = Repeater::fake();
    $this->actingAs($this->chro);

    Livewire::test(SalaryApprovalLevelsPage::class)
        ->assertSee('salaries need no approval')
        ->fillForm(['levels' => [
            ['name' => 'Finance desk', 'approver' => 'people', 'user_ids' => [$this->finance->id]],
            ['name' => 'Manager', 'approver' => 'manager'],
            ['name' => 'HR heads', 'approver' => 'role', 'role_key' => 'vp_hr'],
        ]])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Levels saved');

    [$first, $second] = SalaryApprovalLevel::query()->orderBy('position')->get()->all();

    // Dragged into another order, and one taken away.
    Livewire::test(SalaryApprovalLevelsPage::class)
        ->assertSet('data.levels.0.name', 'Finance desk')
        ->fillForm(['levels' => [
            ['id' => $second->id, 'name' => 'Manager', 'approver' => 'manager'],
            ['id' => $first->id, 'name' => 'Finance desk', 'approver' => 'people', 'user_ids' => [$this->finance->id]],
        ]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(SalaryApprovalLevel::query()->orderBy('position')->pluck('id')->all())->toBe([$second->id, $first->id]);

    Livewire::test(SalaryApprovalLevelsPage::class)
        ->fillForm(['levels' => [['name' => '', 'approver' => 'people', 'user_ids' => []]]])
        ->call('save')
        ->assertHasFormErrors(['levels.0.name' => 'required', 'levels.0.user_ids' => 'required']);
    $undo();

    $this->actingAs($this->recruiter)->get(SalaryApprovalLevelsPage::getUrl())->assertForbidden();
});

test('a recruiter makes an offer and its salary goes to the approvers instead of the candidate', function (): void {
    levelsOfManagerAndFinance();
    $this->actingAs($this->recruiter);

    Livewire::test(CreateOffer::class)
        ->fillForm([
            'candidate_application_id' => $this->application->id,
            'location_id' => $this->mumbai->id,
            'offer_date' => now()->toDateString(),
            'offer_expiry' => now()->addMonth()->toDateString(),
            'expected_joining_date' => now()->addWeeks(3)->toDateString(),
            'offered_ctc' => 600000,
            'approval_note' => 'Earns 5 lakh now',
            'reporting_manager_id' => Employee::factory()->create()->id,
            'details_checked' => true,
        ])
        ->assertSee(['Send salary for approval', 'Send & create another', 'Reporting manager', 'Finance desk'])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified('Salary sent for approval');

    $offer = Offer::query()->sole();

    expect($offer->status)->toBe(OfferStatus::Draft)
        ->and($offer->latestSalaryApproval()->note)->toBe('Earns 5 lakh now');

    Livewire::test(EditOffer::class, ['record' => $offer->getRouteKey()])
        ->assertSee('waiting for approval at level 1 of 2, Reporting manager')
        ->assertFormFieldDisabled('offered_ctc')
        ->assertFormFieldEnabled('offer_expiry')
        ->assertActionHidden('releaseOffer')
        ->assertActionHidden('sendSalaryForApproval')
        ->assertActionVisible('takeSalaryBack')
        ->call('save')
        ->assertHasNoFormErrors();

    Livewire::test(ListOffers::class)
        ->assertSee('Level 1, Reporting manager')
        ->mountAction(TestAction::make('changeStatus')->table($offer))
        ->assertMountedActionModalDontSee('Initiated');
});

test('an approver sees the whole salary with every statutory item, and approves it', function (): void {
    levelsOfManagerAndFinance();
    $approval = salaryOnItsWay();

    // Not their turn yet.
    $this->actingAs($this->finance);
    expect(SalaryApprovalResource::canAccess())->toBeTrue()
        ->and(SalaryApprovalResource::getNavigationBadge())->toBeNull();
    $this->get(SalaryApprovalResource::getUrl('view', ['record' => $approval]))->assertNotFound();

    $this->actingAs($this->manager);
    expect(SalaryApprovalResource::getNavigationBadge())->toBe('1');

    Livewire::test(ListSalaryApprovals::class)
        ->assertSet('activeTab', 'waiting_for_you')
        ->assertCanSeeTableRecords([$approval]);

    Livewire::test(ViewSalaryApproval::class, ['record' => $approval->id])
        ->assertSee(['Asha Verma', 'Earns 5 lakh now', '₹6,00,000', 'House rent allowance', 'PF, own share', 'PF, company', 'Gratuity', 'Professional tax', 'Take-home', 'Finance desk'])
        ->callAction('approve')
        ->assertNotified('Salary approved')
        ->assertActionHidden('approve');

    $this->actingAs($this->finance);

    Livewire::test(ViewSalaryApproval::class, ['record' => $approval->id])
        ->mountAction('changeAndApprove')
        ->assertMountedActionModalSee(['House rent allowance', 'What you changed, and why'])
        ->setActionData(['offered_ctc' => 540000, 'remarks' => 'Above the band'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Salary changed and approved')
        ->assertSee(['Approved salary', '₹5,40,000', 'Above the band', '₹6,00,000 a year → ₹5,40,000 a year']);

    expect($approval->refresh()->status)->toBe(SalaryApprovalStatus::Approved)
        ->and((float) $approval->offer->refresh()->offered_ctc)->toEqual(540000);

    // Still theirs to read, and nothing of the rest of the system.
    $this->get(SalaryApprovalResource::getUrl('view', ['record' => $approval]))->assertOk();
    $this->get(SalaryApprovalResource::getUrl('index'))->assertOk()->assertDontSee('Raise Offer');
});

test('after the last approval the recruiter releases the offer with the approved salary', function (): void {
    levelsOfManagerAndFinance();
    $offer = approvedInOneGo(salaryOnItsWay())->offer->refresh();
    $this->actingAs($this->recruiter);

    Livewire::test(ListOffers::class)
        ->filterTable('ready_to_release', true)
        ->assertCanSeeTableRecords([$offer])
        ->mountAction(TestAction::make('releaseOffer')->table($offer))
        ->assertMountedActionModalSee(['exactly as approved', 'PF, own share'])
        ->fillForm(['details_checked' => true])
        ->callMountedAction()
        ->assertNotified('Offer released');

    expect($offer->refresh()->status)->toBe(OfferStatus::Released)
        ->and($this->application->refresh()->current_stage)->toBe(CandidateStage::OfferReleased);
});

test('a salary sent back is changed on the offer and sent again', function (): void {
    levelsOfManagerAndFinance();
    $approval = salaryOnItsWay();
    $this->actingAs($this->manager);

    Livewire::test(ViewSalaryApproval::class, ['record' => $approval->id])
        ->callAction('sendBack', data: ['reason' => ''])
        ->assertHasActionErrors(['reason' => 'required'])
        ->setActionData(['reason' => 'Too high for this band'])
        ->callMountedAction()
        ->assertNotified('Salary sent back');

    $this->actingAs($this->recruiter);

    Livewire::test(EditOffer::class, ['record' => $approval->offer_id])
        ->assertSee(['Too high for this band', 'The salary was sent back'])
        ->assertFormFieldEnabled('offered_ctc')
        ->fillForm(['offered_ctc' => 500000, 'reporting_manager_id' => Employee::factory()->create()->id])
        ->call('save')
        ->assertHasNoFormErrors()
        ->callAction('sendSalaryForApproval', data: ['note' => 'Now within the band'])
        ->assertNotified('Salary sent for approval');

    $again = SalaryApproval::query()->latest('id')->first();
    $this->actingAs($this->manager);

    Livewire::test(ViewSalaryApproval::class, ['record' => $again->id])
        ->assertSee(['₹5,00,000', 'Sent before', 'Too high for this band']);
});

test('the recruiter ends the approval on the offer to change the salary', function (): void {
    levelsOfManagerAndFinance();
    $offer = approvedInOneGo(salaryOnItsWay())->offer;
    $this->actingAs($this->recruiter);

    Livewire::test(EditOffer::class, ['record' => $offer->id])
        ->assertActionHasLabel('takeSalaryBack', 'Change approved salary')
        ->assertFormFieldDisabled('candidate_full_name')
        ->assertFormFieldDisabled('candidate_email')
        ->assertFormFieldDisabled('offer_letter_template_id')
        ->assertFormFieldDisabled('offered_ctc')
        ->assertFormFieldDisabled('offer_expiry')
        ->assertFormFieldDisabled('expected_joining_date')
        ->assertFormFieldDisabled('reporting_manager_id')
        ->assertFormFieldDisabled('remarks')
        ->assertActionHidden('customizeOfferLetter')
        ->assertDontSee('Save changes')
        ->callAction('takeSalaryBack', data: ['reason' => 'The candidate wants more'])
        ->assertNotified('You can change the offer now')
        ->assertFormFieldEnabled('offer_expiry')
        ->assertFormFieldEnabled('remarks')
        ->assertSee('Save changes')
        ->assertActionHidden('releaseOffer')
        ->assertActionVisible('sendSalaryForApproval');
});

test('an approved offer has no way to edit it or its letter in the list', function (): void {
    levelsOfManagerAndFinance();
    $approval = salaryOnItsWay();
    $this->actingAs($this->recruiter);
    Livewire::test(ListOffers::class)->assertTableActionVisible('edit', $approval->offer)->assertTableActionVisible('chooseOfferLetter', $approval->offer);

    $offer = approvedInOneGo($approval)->offer;
    $this->actingAs($this->recruiter);

    Livewire::test(ListOffers::class)
        ->assertTableActionHidden('edit', $offer->fresh())
        ->assertTableActionHidden('chooseOfferLetter', $offer->fresh())
        ->assertTableActionVisible('downloadOfferLetter', $offer->fresh());
});

test('an approver of two levels decides on the one on their screen only', function (): void {
    SalaryApprovalLevel::factory()->people($this->finance)->create(['name' => 'First look']);
    SalaryApprovalLevel::factory()->people($this->finance)->create(['name' => 'Second look']);
    $approval = salaryOnItsWay();
    $this->actingAs($this->finance);
    $opened = Livewire::test(ViewSalaryApproval::class, ['record' => $approval->id])->mountAction('approve');
    // Meanwhile, in another window.
    app(SalaryApprovalService::class)->approve($approval->currentStep(), $this->finance, ['offered_ctc' => 900000], 'Raised');

    $opened->callMountedAction()->assertNotified('Not approved');

    expect($approval->refresh()->currentStep()->name)->toBe('Second look');
});

test('only those a salary concerns can read it', function (): void {
    levelsOfManagerAndFinance();
    $approval = salaryOnItsWay();
    $view = SalaryApprovalResource::getUrl('view', ['record' => $approval]);

    $this->actingAs(staffMember('recruiter'))->get($view)->assertNotFound();
    $this->actingAs(staffMember('employee'))->get(SalaryApprovalResource::getUrl('index'))->assertForbidden();
    $this->actingAs($this->recruiter)->get($view)->assertOk();
    $this->actingAs($this->chro)->get($view)->assertOk();
});

test('the application says the salary is waiting, and leads to the offer', function (): void {
    levelsOfManagerAndFinance();
    $approval = salaryOnItsWay();
    $this->actingAs($this->recruiter);
    $move = fn () => Livewire::test(ListCandidateApplications::class)->mountAction(TestAction::make('advanceStage')->table($this->application->refresh()));

    $move()->assertMountedActionModalSee(['Waiting for the approval of the salary', 'level 1 of 2, Reporting manager']);
    approvedInOneGo($approval);
    $move()->assertMountedActionModalSee(['The salary is approved', 'Release offer']);
});

test('the search finds what a recruiter does with an approved salary', function (): void {
    $this->actingAs($this->recruiter);
    $titles = fn (): array => array_column(CommandCatalog::all(), 'title');
    expect($titles())->not->toContain('Send salary for approval')->not->toContain('Release offer');

    levelsOfManagerAndFinance();
    expect($titles())->toContain('Send salary for approval')->toContain('Release offer')->toContain('Take salary back from approval');
});

test('without levels the offer screens are as they were', function (): void {
    $this->actingAs($this->recruiter);

    Livewire::test(CreateOffer::class)->assertDontSee('Send salary for approval')->assertDontSee('Note for the approvers');
    Livewire::test(ListOffers::class)->assertDontSee('Salary approval');
    expect(SalaryApprovalResource::canAccess())->toBeFalse();
});
