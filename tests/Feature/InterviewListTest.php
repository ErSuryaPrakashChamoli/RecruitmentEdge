<?php

use App\Enums\InterviewStatus;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
});

function interviewListUser(Employee $employee, string $role): User
{
    $user = User::factory()->create(['employee_id' => $employee->id]);
    $user->assignRole($role);

    return $user;
}

function interviewListInterview(Employee $recruiter, string $candidateName): Interview
{
    return Interview::factory()->create([
        'candidate_application_id' => CandidateApplication::factory()->create([
            'candidate_id' => Candidate::factory()->create(['full_name' => $candidateName])->id,
            'recruiter_id' => $recruiter->id,
        ])->id,
        'interviewer_id' => $recruiter->id,
        'scheduled_at' => now(),
        'status' => InterviewStatus::Scheduled,
    ]);
}

test('the interview pages open and leave out an interview whose application or candidate was deleted', function (string $path, string $role, string $deleted): void {
    $recruiter = Employee::factory()->create();
    interviewListInterview($recruiter, 'Asha Present');
    $orphan = interviewListInterview($recruiter, 'Ravi Removed');
    $editUrl = "/interviews/{$orphan->id}/edit";
    $deleted === 'candidate' ? $orphan->candidateApplication->candidate->delete() : $orphan->candidateApplication->delete();

    $response = actingAs(interviewListUser($recruiter, $role))->get("/admin/acme/{$path}");

    $response->assertSee('Asha Present')->assertDontSee('Ravi Removed')->assertDontSee($editUrl);
})->with([
    'interviews list' => 'interviews',
    'interview calendar' => 'interview-workspace',
])->with(['recruiter', 'chro'])->with(['application', 'candidate']);

test('access to an interview whose application was deleted follows its interviewer', function (): void {
    $interviewer = Employee::factory()->create();
    $interview = interviewListInterview($interviewer, 'Ravi Removed');
    $interview->candidateApplication->delete();
    $interview = $interview->fresh();

    expect(interviewListUser($interviewer, 'recruiter')->can('view', $interview))->toBeTrue()
        ->and(interviewListUser(Employee::factory()->create(), 'recruiter')->can('view', $interview))->toBeFalse();
});
