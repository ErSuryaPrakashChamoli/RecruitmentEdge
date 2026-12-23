<?php

use App\Enums\CandidateStage;
use App\Enums\EmploymentType;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Filament\Resources\Offers\Pages\CreateOffer;
use App\Filament\Resources\Offers\Pages\EditOffer;
use App\Filament\Resources\Offers\Pages\ListOffers;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Models\RecruitmentRequisition;
use App\Models\Role;
use App\Models\SalaryStructure;
use App\Models\User;
use App\Services\EmployeeConversionService;
use App\Services\Integrations\Humiq\HumiqPayload;
use App\Services\OfferLetterRenderer;
use App\Services\OfferPosition;
use App\Services\OfferService;
use App\Services\PhoneNumber;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/*
 * Raising an offer, the recruiter checks every detail the letter is written with (owner, 2026-12-23): the candidate's
 * name, mobile, email and address as RMS has them, and the designation, department, location and employment type, taken
 * from the requisition and changed for this offer where they differ. Nothing is created or released until the recruiter
 * ticks that they have checked them.
 */

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);

    $this->recruiter = Employee::factory()->create();
    $this->user = User::factory()->create(['employee_id' => $this->recruiter->id])->assignRole('recruiter');
    actingAs($this->user);

    $this->sales = Department::factory()->create(['name' => 'Sales']);
    $this->marketing = Department::factory()->create(['name' => 'Marketing']);
    $this->application = CandidateApplication::factory()->create([
        'recruiter_id' => $this->recruiter->id,
        'current_stage' => CandidateStage::Selected,
        'requisition_id' => RecruitmentRequisition::factory()->create(['department_id' => $this->sales->id, 'employment_type' => EmploymentType::Permanent])->id,
    ]);
    $this->application->candidate->update(['full_name' => 'Asha Verma', 'mobile' => '9876543210', 'email' => 'asha@example.com']);
});

/**
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function offerDetailsForm(array $with = []): array
{
    return [
        'offer_date' => now()->toDateString(),
        'offer_expiry' => now()->addDays(7)->toDateString(),
        'expected_joining_date' => now()->addMonth()->toDateString(),
        'offered_ctc' => 600000,
        'reporting_manager_id' => Employee::factory()->create()->id,
        'details_checked' => true,
        ...$with,
    ];
}

function raisedOffer(): Offer
{
    return Offer::query()->where('candidate_application_id', test()->application->id)->sole();
}

describe('the offer form', function (): void {
    test('starts with what RMS has for the candidate and the requisition, and the offer says what the recruiter changes', function (): void {
        Livewire::withQueryParams(['application' => $this->application->id])
            ->test(CreateOffer::class)
            ->assertSet('data.candidate_full_name', 'Asha Verma')
            ->assertSet('data.candidate_email', 'asha@example.com')
            ->assertSet('data.department_id', $this->sales->id)
            ->assertSet('data.employment_type', EmploymentType::Permanent->value)
            ->fillForm(offerDetailsForm(['department_id' => $this->marketing->id, 'employment_type' => EmploymentType::Contract->value]))
            ->call('create')
            ->assertHasNoFormErrors();

        $says = app(OfferLetterRenderer::class)->mergeTagValues(raisedOffer());

        expect(raisedOffer())->department_id->toBe($this->marketing->id)->employment_type->toBe(EmploymentType::Contract)
            ->and($says['department'])->toBe('Marketing')
            ->and($says['employment_type'])->toBe('Contract');
    });

    test('saves to the candidate the name, mobile and email the recruiter puts right', function (): void {
        Livewire::withQueryParams(['application' => $this->application->id])
            ->test(CreateOffer::class)
            ->fillForm(offerDetailsForm(['candidate_full_name' => 'Asha Verma Rao', 'candidate_mobile' => '9123456789', 'candidate_email' => 'asha.rao@example.com']))
            ->call('create')
            ->assertHasNoFormErrors();

        expect($this->application->candidate->fresh())
            ->full_name->toBe('Asha Verma Rao')
            ->mobile->toBe(PhoneNumber::stored('9123456789'))
            ->email->toBe('asha.rao@example.com')
            ->and(app(OfferLetterRenderer::class)->mergeTagValues(raisedOffer())['candidate_email'])->toBe('asha.rao@example.com');

        Livewire::test(EditOffer::class, ['record' => raisedOffer()->id])
            ->assertSet('data.candidate_email', 'asha.rao@example.com')
            ->fillForm(['candidate_email' => 'asha.v@example.com'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->application->candidate->fresh()->email)->toBe('asha.v@example.com');
    });

    test('refuses a new mobile that is not one, but not an old one the candidate already had', function (?string $old, string $typed, bool $refused): void {
        if ($old !== null) {
            lifecycleFixture(fn () => $this->application->candidate->forceFill(['mobile' => $old])->saveQuietly());
        }

        $page = Livewire::withQueryParams(['application' => $this->application->id])
            ->test(CreateOffer::class)
            ->fillForm(offerDetailsForm(['candidate_mobile' => $typed]))
            ->call('create');

        $refused ? $page->assertHasFormErrors(['candidate_mobile']) : $page->assertHasNoFormErrors();
        expect(Offer::query()->exists())->toBe(! $refused);
    })->with([
        'a new one that is not a mobile' => [null, '12345', true],
        'the one it had before mobiles were checked' => ['12345', '12345', false],
    ]);

    test('shows, but does not let change, the details of a candidate the recruiter may not change', function (): void {
        Role::findByName('recruiter')->revokePermissionTo('candidates.update');

        Livewire::withQueryParams(['application' => $this->application->id])
            ->test(CreateOffer::class)
            ->assertSet('data.candidate_full_name', 'Asha Verma')
            ->assertFormFieldDisabled('candidate_full_name')
            ->assertFormFieldDisabled('candidate_mobile')
            ->assertFormFieldDisabled('candidate_email');

        expect(fn () => app(OfferService::class)->correctCandidate($this->application, ['email' => 'someone@example.com'], $this->user))
            ->toThrow(DomainException::class, 'You may not change this candidate\'s details')
            ->and($this->application->candidate->fresh()->email)->toBe('asha@example.com');
    });

    test('makes no offer until the recruiter ticks that the details are checked', function (): void {
        Livewire::withQueryParams(['application' => $this->application->id])
            ->test(CreateOffer::class)
            ->fillForm(offerDetailsForm(['details_checked' => false]))
            ->call('create')
            ->assertHasFormErrors(['details_checked' => 'accepted']);

        expect(Offer::query()->count())->toBe(0);
    });

    test('of an offer from before has the requisition\'s department and employment type', function (): void {
        $offer = Offer::factory()->create(['candidate_application_id' => $this->application->id, 'status' => OfferStatus::Initiated, 'department_id' => null, 'employment_type' => null]);

        Livewire::test(EditOffer::class, ['record' => $offer->id])
            ->assertSet('data.department_id', $this->sales->id)
            ->assertSet('data.employment_type', EmploymentType::Permanent->value);

        expect(app(OfferLetterRenderer::class)->mergeTagValues($offer))->department->toBe('Sales')->employment_type->toBe('Permanent');
    });
});

describe('releasing', function (): void {
    beforeEach(function (): void {
        $this->user->syncRoles(['manager']);
        $this->offer = Offer::factory()->create(['candidate_application_id' => $this->application->id, 'status' => OfferStatus::Initiated, 'department_id' => $this->marketing->id, 'employment_type' => EmploymentType::Contract]);
    });

    test('shows what the letter says, and waits for the tick that it was checked', function (): void {
        Livewire::test(ListOffers::class)
            ->mountAction(TestAction::make('releaseOffer')->table($this->offer))
            ->assertMountedActionModalSee(['What the letter says', 'Candidate: Asha Verma', 'Email: asha@example.com', 'Department: Marketing', 'Employment type: Contract'])
            ->callMountedAction()
            ->assertHasFormErrors(['details_checked' => 'accepted']);

        expect($this->offer->fresh()->status)->toBe(OfferStatus::Initiated);
    });

    test('through Change Status also shows what the letter says, and waits for the tick', function (): void {
        Livewire::test(ListOffers::class)
            ->mountAction(TestAction::make('changeStatus')->table($this->offer))
            ->fillForm(['to_status' => OfferStatus::Released->value])
            ->assertMountedActionModalSee(['What the letter says', 'Department: Marketing'])
            ->callMountedAction()
            ->assertHasFormErrors(['details_checked' => 'accepted']);

        expect($this->offer->fresh()->status)->toBe(OfferStatus::Initiated);
    });

    test('a revision to another department and employment type is what the offer says once released', function (): void {
        Livewire::test(ListOffers::class)->callAction(TestAction::make('releaseOffer')->table($this->offer), data: ['details_checked' => true]);

        Livewire::test(ListOffers::class)
            ->callAction(TestAction::make('requestRevision')->table($this->offer->fresh()), data: ['department_id' => $this->sales->id, 'employment_type' => EmploymentType::Permanent->value, 'reason' => 'Moved to sales'])
            ->assertNotified('Revision requested');

        app(OfferService::class)->releaseRevision($this->offer->revisions()->where('revision', 2)->sole(), auth()->user());

        expect($this->offer->fresh())->department_id->toBe($this->sales->id)->employment_type->toBe(EmploymentType::Permanent);
    });
});

test('the letter and the salary structure made for a department are the ones of the offer\'s department', function (): void {
    SalaryStructure::factory()->default()->create();
    $letter = OfferLetterTemplate::factory()->create(['applies_to' => ['department_ids' => [$this->marketing->id]]]);
    $structure = SalaryStructure::factory()->create(['applies_to' => ['department_ids' => [$this->marketing->id]]]);
    $offer = Offer::factory()->create(['candidate_application_id' => $this->application->id, 'status' => OfferStatus::Initiated, 'department_id' => $this->marketing->id]);

    expect(app(OfferLetterRenderer::class)->templateFor($offer)?->id)->toBe($letter->id)
        ->and(SalaryStructure::for(OfferPosition::of($offer))?->id)->toBe($structure->id);
});

test('HumIQ and the employee record get the offer\'s department and employment type', function (): void {
    $joining = CandidateJoining::factory()->withAcceptedOffer()->create(['status' => JoiningStatus::Joined]);
    lifecycleFixture(fn () => $joining->offer->forceFill(['department_id' => $this->marketing->id, 'employment_type' => EmploymentType::Internship])->saveQuietly());

    expect(HumiqPayload::data($joining->offer->fresh())['position'])->department->toBe('Marketing')->employment_type->toBe('Internship')
        ->and(app(EmployeeConversionService::class)->convert($joining->fresh(['candidateApplication']), User::factory()->create()->assignRole('chro'), Employee::factory()->create()->id)->department_id)->toBe($this->marketing->id);
});
