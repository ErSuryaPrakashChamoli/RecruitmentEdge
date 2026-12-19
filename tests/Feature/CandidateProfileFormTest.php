<?php

use App\Enums\SalaryBasis;
use App\Filament\Resources\Candidates\Pages\CreateCandidate;
use App\Filament\Resources\Candidates\Pages\EditCandidate;
use App\Models\Candidate;
use App\Models\CandidateSource;
use App\Models\Employee;
use App\Models\User;
use App\Services\ExperienceDuration;
use Database\Seeders\RolePermissionSeeder;
use Filament\Forms\Components\Select;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);

    $user = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    $user->assignRole('recruiter');
    actingAs($user);

    $this->source = CandidateSource::factory()->create();
});

test('a complete profile is saved with experience in years and months and a monthly salary basis', function (): void {
    Livewire::test(CreateCandidate::class)
        ->fillForm(completeCandidateFormData([
            'source_id' => $this->source->id,
            'expected_salary_basis' => SalaryBasis::MonthlyNetPay->value,
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $candidate = Candidate::query()->where('email', 'asha.verma@example.com')->sole();

    expect((float) $candidate->total_experience)->toBe(4.25)
        ->and((float) $candidate->relevant_experience)->toBe(2.75)
        ->and(ExperienceDuration::label($candidate->total_experience))->toBe('4 yrs 3 mos')
        ->and($candidate->current_salary_basis)->toBe(SalaryBasis::MonthlyCtc)
        ->and($candidate->expected_salary_basis)->toBe(SalaryBasis::MonthlyNetPay)
        ->and($candidate->skills)->toBe(['Sourcing', 'Boolean search'])
        ->and($candidate->resume_path)->not->toBeNull();
});

test('the details a recruiter needs to shortlist are required', function (): void {
    $required = [
        'email', 'current_city', 'qualification', 'current_company', 'current_designation',
        'total_experience_years', 'relevant_experience_years', 'current_salary', 'expected_salary',
        'notice_period_days', 'skills', 'resume_path',
    ];

    Livewire::test(CreateCandidate::class)
        ->fillForm(completeCandidateFormData([
            'source_id' => $this->source->id,
            ...array_fill_keys($required, null),
        ]))
        ->call('create')
        ->assertHasFormErrors(array_fill_keys($required, 'required'));

    expect(Candidate::query()->count())->toBe(0);
});

test('relevant experience cannot exceed total experience, and months stop at 11', function (): void {
    Livewire::test(CreateCandidate::class)
        ->fillForm(completeCandidateFormData([
            'source_id' => $this->source->id,
            'relevant_experience_years' => 5,
            'total_experience_months' => 12,
        ]))
        ->call('create')
        ->assertHasFormErrors(['relevant_experience_years', 'total_experience_months' => 'max']);
});

test('the experience conflict shows as soon as either field changes, and clears once it is corrected', function (): void {
    $message = 'Relevant experience cannot be more than total experience.';

    Livewire::test(CreateCandidate::class)
        ->set('data.total_experience_years', 2)
        ->set('data.total_experience_months', 1)
        ->assertHasNoErrors()
        ->set('data.relevant_experience_years', 2)
        ->set('data.relevant_experience_months', 5)
        ->assertHasErrors(['data.relevant_experience_years' => $message])
        ->set('data.total_experience_years', 3)
        ->assertHasNoErrors(['data.relevant_experience_years'])
        ->set('data.total_experience_years', 1)
        ->assertHasErrors(['data.relevant_experience_years' => $message]);
});

test('qualification and city are searchable dropdowns that forgive spelling', function (string $field, string $typed, string $expectedFirst, bool $offersTyped): void {
    Livewire::test(CreateCandidate::class)
        ->assertFormFieldExists($field, function (Select $select) use ($typed, $expectedFirst, $offersTyped): bool {
            $results = $select->getSearchResults($typed);

            return $select->isSearchable()
                && $select->getOptions() !== []
                && array_key_first($results) === $expectedFirst
                && (($results[$typed] ?? null) === "Use \"{$typed}\"") === $offersTyped;
        });
})->with([
    'dots and case are ignored' => ['qualification', 'ba', 'B.A.', false],
    'an unlisted qualification can be used' => ['qualification', 'Diploma in Yoga', 'Diploma in Yoga', true],
    'a listed city' => ['current_city', 'pune', 'Pune', false],
    'an old city name' => ['current_city', 'Gurgaon', 'Gurugram', false],
    'a town that is not listed' => ['current_city', 'Ropar', 'Ropar', true],
    'the preferred location uses the same list' => ['location', 'Bangalore', 'Bengaluru', false],
]);

test('a qualification and city stored before the lists existed are kept when the record is edited', function (): void {
    $candidate = Candidate::factory()->create(['qualification' => 'Ba', 'current_city' => 'Old Town', 'created_by' => auth()->user()->employee_id]);

    Livewire::test(EditCandidate::class, ['record' => $candidate->getRouteKey()])
        ->assertSchemaStateSet(['qualification' => 'Ba', 'current_city' => 'Old Town'])
        ->fillForm(completeCandidateFormData(['source_id' => $this->source->id, 'qualification' => 'Ba', 'current_city' => 'Old Town']))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($candidate->fresh()->qualification)->toBe('Ba')
        ->and($candidate->fresh()->current_city)->toBe('Old Town');
});

test('a JPEG photo of a resume is accepted', function (): void {
    Livewire::test(CreateCandidate::class)
        ->fillForm(completeCandidateFormData([
            'source_id' => $this->source->id,
            'resume_path' => UploadedFile::fake()->image('resume-photo.jpg'),
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Candidate::query()->sole()->resume_path)->toEndWith('.jpg');
});

test('editing shows stored experience as years and months and keeps it exact', function (): void {
    $candidate = Candidate::factory()->create(['total_experience' => 6.42, 'relevant_experience' => 1.08, 'created_by' => auth()->user()->employee_id]);

    Livewire::test(EditCandidate::class, ['record' => $candidate->getRouteKey()])
        ->assertSchemaStateSet([
            'total_experience_years' => 6,
            'total_experience_months' => 5,
            'relevant_experience_years' => 1,
            'relevant_experience_months' => 1,
        ]);
});

test('a salary saved before monthly figures asks to be checked', function (): void {
    $older = Candidate::factory()->create(['expected_salary' => 900000, 'created_by' => auth()->user()->employee_id]);
    $monthly = Candidate::factory()->create(['expected_salary' => 75000, 'expected_salary_basis' => SalaryBasis::MonthlyCtc, 'current_salary' => null, 'created_by' => auth()->user()->employee_id]);

    Livewire::test(EditCandidate::class, ['record' => $older->getRouteKey()])->assertSee('it may be a yearly amount');
    Livewire::test(EditCandidate::class, ['record' => $monthly->getRouteKey()])->assertDontSee('it may be a yearly amount');
});

test('every month round-trips through decimal years', function (int $months): void {
    $stored = ExperienceDuration::toYears(3, $months);

    expect(ExperienceDuration::fromYears(number_format($stored, 2, '.', '')))->toBe(['years' => 3, 'months' => $months]);
})->with(range(0, 11));
