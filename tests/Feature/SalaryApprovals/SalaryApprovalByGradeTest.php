<?php

use App\Enums\CandidateStage;
use App\Filament\Resources\SalaryApprovals\Pages\ViewSalaryApproval;
use App\Models\CandidateApplication;
use App\Models\HumiqCatalogue;
use App\Models\Location;
use App\Models\Offer;
use App\Models\SalaryApprovalLevel;
use App\Models\SalaryStructure;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\OfferService;
use App\Services\SalaryApprovals\SalaryApprovalService;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;

/**
 * A salary structure whose allowance goes by the HumIQ grade, which is chosen on the offer and not where a salary is approved.
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    HumiqCatalogue::factory()->create();
    app(HumiqCatalogues::class)->forget();

    $this->finance = staffMember('employee');
    $this->recruiter = staffMember('recruiter', staffMember('manager'));
    SalaryApprovalLevel::factory()->people($this->finance)->create(['name' => 'Finance desk']);

    $this->structure = SalaryStructure::factory()->default()->create(['components' => [
        ['name' => 'Basic', 'type' => 'earning', 'category' => 'basic', 'calculation' => 'percent_of_ctc', 'value' => 50],
        ['name' => 'Grade allowance', 'type' => 'earning', 'calculation' => 'formula', 'formula' => 'lookup(grade, "G1", 1600, "G2", 2400, 0)'],
        ['name' => 'Special allowance', 'type' => 'earning', 'calculation' => 'balance'],
    ]]);

    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Selected, 'recruiter_id' => $this->recruiter->employee_id]);
    $this->approval = app(OfferService::class)->propose([
        'offer_code' => 'OFR-1',
        'candidate_application_id' => $application->id,
        'designation_id' => $application->requisition->designation_id,
        'location_id' => Location::factory()->create(['city' => 'Mumbai', 'state' => 'Maharashtra', 'country' => 'India'])->id,
        'offer_date' => now()->toDateString(),
        'offer_expiry' => now()->addMonth()->toDateString(),
        'expected_joining_date' => now()->addWeeks(3)->toDateString(),
        'offered_ctc' => 600000,
        'humiq_grade_code' => 'G2',
    ], $this->recruiter)->latestSalaryApproval();
});

test('an approver who changes the salary sees it worked out for the grade of the offer', function (): void {
    $this->actingAs($this->finance);

    Livewire::test(ViewSalaryApproval::class, ['record' => $this->approval->id])
        ->mountAction('changeAndApprove')
        ->assertMountedActionModalSee(['Grade allowance', '2,400'])
        ->assertMountedActionModalDontSee('goes by the grade in HumIQ')
        ->setActionData(['offered_ctc' => 540000, 'remarks' => 'Above the band'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($this->approval->refresh()->offer->breakup()->row('grade_allowance')['monthly'])->toEqual(2400);
});

test('once a salary is approved, only another grade is refused, not a save with the same one', function (): void {
    app(SalaryApprovalService::class)->approve($this->approval->currentStep(), $this->finance);
    $offer = Offer::query()->sole();
    // The approved salary stays as it was approved, whatever happens to the structure.
    $this->structure->update(['components' => array_replace_recursive($this->structure->components, [0 => ['value' => 40]])]);

    app(OfferService::class)->updateTerms($offer, ['humiq_grade_code' => 'G2', 'humiq_level_code' => 'L1', 'offered_ctc' => 600000]);
    expect($offer->refresh())->humiq_level_code->toBe('L1')->breakup()->row('basic')->monthly->toEqual(25000);

    expect(fn () => app(OfferService::class)->updateTerms($offer, ['humiq_grade_code' => 'G1']))->toThrow(DomainException::class, 'The salary was approved');
});
