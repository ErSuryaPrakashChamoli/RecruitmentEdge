<?php

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\OfferStatus;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\Offers\Pages\CreateOffer;
use App\Filament\Resources\Offers\Pages\EditOffer;
use App\Filament\Resources\Offers\Pages\ListOffers;
use App\Filament\Resources\Offers\RelationManagers\StatusHistoryRelationManager;
use App\Filament\Resources\Offers\Tables\OffersTable;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Offer;
use App\Models\SavedTableView;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);

    $this->recruiter = Employee::factory()->create();
    $this->application = CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->id]);
    $this->offer = Offer::factory()->create([
        'candidate_application_id' => $this->application->id,
        'status' => OfferStatus::Initiated,
    ]);
});

function actingAsOfferUser(Employee $employee, string $role): User
{
    $user = User::factory()->create(['employee_id' => $employee->id]);
    $user->assignRole($role);
    actingAs($user);

    return $user;
}

test('the release action and Released option are only available with offers.release', function (): void {
    actingAsOfferUser($this->recruiter, 'assistant_manager');

    Livewire::test(ListOffers::class)
        ->assertActionHidden(TestAction::make('releaseOffer')->table($this->offer))
        ->assertActionVisible(TestAction::make('changeStatus')->table($this->offer));

    expect(OffersTable::statusOptionsFor($this->offer))->not->toHaveKey(OfferStatus::Released->value)
        ->toHaveKey(OfferStatus::Withdrawn->value);
});

test('a user with offers.release can release an offer from the table', function (): void {
    actingAsOfferUser($this->recruiter, 'manager');

    expect(OffersTable::statusOptionsFor($this->offer))->toHaveKey(OfferStatus::Released->value);

    Livewire::test(ListOffers::class)
        ->callAction(TestAction::make('releaseOffer')->table($this->offer), data: ['remarks' => 'Approved by manager', 'details_checked' => true])
        ->assertNotified('Offer released');

    expect($this->offer->refresh()->status)->toBe(OfferStatus::Released)
        ->and($this->offer->statusHistory()->first()->remarks)->toBe('Approved by manager');
});

test('a service rule violation while releasing shows a notification instead of an error page', function (): void {
    actingAsOfferUser($this->recruiter, 'manager');
    lifecycleFixture(fn () => $this->application->forceFill(['status' => ApplicationStatus::Rejected])->save());

    Livewire::test(ListOffers::class)
        ->callAction(TestAction::make('releaseOffer')->table($this->offer), data: ['details_checked' => true])
        ->assertNotified('Offer status could not be changed');

    expect($this->offer->refresh()->status)->toBe(OfferStatus::Initiated);
});

test('the offer letter PDF can be downloaded from the table and the edit page', function (): void {
    actingAsOfferUser($this->recruiter, 'recruiter');

    Livewire::test(ListOffers::class)
        ->callAction(TestAction::make('downloadOfferLetter')->table($this->offer))
        ->assertFileDownloaded("offer-letter-{$this->offer->offer_code}.pdf");

    Livewire::test(EditOffer::class, ['record' => $this->offer->getRouteKey()])
        ->callAction('downloadOfferLetter')
        ->assertFileDownloaded("offer-letter-{$this->offer->offer_code}.pdf");
});

test('creating an offer from the panel initiates it and writes its status history from the start', function (): void {
    actingAsOfferUser($this->recruiter, 'recruiter');
    $selected = CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->id, 'current_stage' => CandidateStage::Selected]);

    Livewire::test(CreateOffer::class)
        ->fillForm([
            'candidate_application_id' => $selected->id,
            'offer_date' => now()->toDateString(),
            'offer_expiry' => now()->addDays(7)->toDateString(),
            'expected_joining_date' => now()->addMonth()->toDateString(),
            'offered_ctc' => 750000,
            'reporting_manager_id' => Employee::factory()->create()->id,
            'details_checked' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $offer = Offer::query()->where('offered_ctc', 750000)->sole();
    $history = $offer->statusHistory()->reorder('id')->get();

    expect($offer->status)->toBe(OfferStatus::Initiated)
        ->and($history->pluck('from_status')->all())->toBe([null, OfferStatus::Draft])
        ->and($history->pluck('to_status')->all())->toBe([OfferStatus::Draft, OfferStatus::Initiated])
        ->and($history->pluck('changed_by')->unique()->all())->toBe([$this->recruiter->id])
        ->and($selected->refresh()->current_stage)->toBe(CandidateStage::OfferInitiated);
});

test('raising an offer from an application pre-selects it and its requisition defaults', function (): void {
    actingAsOfferUser($this->recruiter, 'recruiter');
    $requisition = $this->application->requisition;

    Livewire::withQueryParams(['application' => $this->application->id])
        ->test(CreateOffer::class)
        ->assertSet('data.candidate_application_id', $this->application->id)
        ->assertSet('data.designation_id', $requisition->designation_id)
        ->assertSet('data.location_id', $requisition->location_id);
});

test('an out-of-scope application is neither pre-selected nor accepted on the offer form', function (): void {
    $outsiderApplication = CandidateApplication::factory()->create(['recruiter_id' => Employee::factory()->create()->id]);
    actingAsOfferUser($this->recruiter, 'recruiter');

    Livewire::withQueryParams(['application' => $outsiderApplication->id])
        ->test(CreateOffer::class)
        ->assertSet('data.candidate_application_id', null)
        ->fillForm([
            'candidate_application_id' => $outsiderApplication->id,
            'offer_date' => now()->toDateString(),
        ])
        ->call('create')
        ->assertHasFormErrors(['candidate_application_id']);

    expect($outsiderApplication->offers()->exists())->toBeFalse();
});

test('the offer form application picker searches by candidate name within the hierarchy', function (): void {
    $selected = CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->id, 'current_stage' => CandidateStage::Selected]);
    $selected->candidate->update(['full_name' => 'Pickable Offer Candidate']);
    CandidateApplication::factory()->create(['recruiter_id' => Employee::factory()->create()->id, 'current_stage' => CandidateStage::Selected])
        ->candidate->update(['full_name' => 'Pickable Outsider Candidate']);
    actingAsOfferUser($this->recruiter, 'recruiter');

    $picker = Livewire::test(CreateOffer::class)->instance()->form->getFlatFields()['candidate_application_id'];

    expect($picker->getSearchResults('Pickable'))->toHaveCount(1)
        ->toHaveKey($selected->id);
});

test('the offer status history relation manager lists the trail read-only', function (): void {
    actingAsOfferUser($this->recruiter, 'recruiter');
    $history = $this->offer->statusHistory()->create(['from_status' => OfferStatus::Draft, 'to_status' => OfferStatus::Initiated]);

    expect(OfferResource::getRelations())->toContain(StatusHistoryRelationManager::class);

    Livewire::test(StatusHistoryRelationManager::class, ['ownerRecord' => $this->offer, 'pageClass' => EditOffer::class])
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$history]);
});

test('the offers list supports saved table views', function (): void {
    $user = actingAsOfferUser($this->recruiter, 'recruiter');

    Livewire::test(ListOffers::class)
        ->set('tableFilters', ['status' => ['value' => OfferStatus::Released->value]])
        ->callAction(TestAction::make('saveTableView'), data: ['name' => 'Released offers', 'is_default' => false]);

    expect(SavedTableView::query()->where('user_id', $user->id)->sole()->resource)->toBe(ListOffers::class);
});

test('offer global search finds offers by code and candidate name within the hierarchy', function (): void {
    $this->application->candidate->update(['full_name' => 'Searchable Offer Candidate']);
    $outsiderOffer = Offer::factory()->create([
        'candidate_application_id' => CandidateApplication::factory()->create(['recruiter_id' => Employee::factory()->create()->id])->id,
    ]);

    actingAsOfferUser($this->recruiter, 'recruiter');

    expect(OfferResource::getGlobalSearchResults($this->offer->offer_code)->pluck('title')->first())->toContain($this->offer->offer_code)
        ->and(OfferResource::getGlobalSearchResults('Searchable Offer Candidate'))->toHaveCount(1)
        ->and(OfferResource::getGlobalSearchResults($outsiderOffer->offer_code))->toBeEmpty();
});
