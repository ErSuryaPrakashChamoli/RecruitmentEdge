<?php

use App\Enums\CandidateStage;
use App\Filament\Resources\Interviews\Pages\CreateInterview;
use App\Filament\Resources\Offers\Pages\CreateOffer;
use App\Filament\Resources\RecruitmentRequisitions\Pages\CreateRecruitmentRequisition;
use App\Models\CandidateApplication;
use App\Models\Interviewer;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);

    $user = User::factory()->create();
    $user->assignRole('chro');
    actingAs($user);
});

test('a requisition needs its location, requirements, budget, hiring manager and target joining date', function (): void {
    $required = ['location_id', 'qualification', 'experience_min', 'experience_max', 'salary_min', 'salary_max', 'skills', 'hiring_manager_id', 'target_joining_date'];

    Livewire::test(CreateRecruitmentRequisition::class)
        ->fillForm(completeRequisitionFormData(array_fill_keys($required, null)))
        ->call('create')
        ->assertHasFormErrors(array_fill_keys($required, 'required'));
});

test('a requisition\'s ranges must run upwards', function (): void {
    Livewire::test(CreateRecruitmentRequisition::class)
        ->fillForm(completeRequisitionFormData(['experience_min' => 5, 'experience_max' => 2, 'salary_min' => 50000, 'salary_max' => 40000]))
        ->call('create')
        ->assertHasFormErrors(['experience_max' => 'gte', 'salary_max' => 'gte']);
});

test('an offer needs its designation, location, CTC, validity and expected joining date', function (): void {
    $selected = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Selected]);

    Livewire::test(CreateOffer::class)
        ->fillForm([
            'candidate_application_id' => $selected->id,
            'offer_date' => now()->toDateString(),
            'designation_id' => null,
            'location_id' => null,
        ])
        ->call('create')
        ->assertHasFormErrors([
            'designation_id' => 'required',
            'location_id' => 'required',
            'offered_ctc' => 'required',
            'offer_expiry' => 'required',
            'expected_joining_date' => 'required',
        ]);
});

test('an in-person interview needs a venue; a video interview does not', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Screened]);
    $schedule = [
        'candidate_application_id' => $application->id,
        'interviewer_id' => Interviewer::factory()->create()->employee_id,
        'scheduled_at' => now()->addDay(),
    ];

    Livewire::test(CreateInterview::class)
        ->fillForm([...$schedule, 'mode' => 'in_person'])
        ->call('create')
        ->assertHasFormErrors(['location' => 'required']);

    Livewire::test(CreateInterview::class)
        ->fillForm([...$schedule, 'mode' => 'video_call', 'meeting_link' => 'https://meet.example.com/abc'])
        ->call('create')
        ->assertHasNoFormErrors();
});
