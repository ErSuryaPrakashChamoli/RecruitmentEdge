<?php

use App\Filament\Resources\Candidates\Pages\CreateCandidate;
use App\Filament\Resources\Employees\Pages\EditEmployee;
use App\Models\Candidate;
use App\Models\CandidateSource;
use App\Models\Employee;
use App\Models\User;
use App\Rules\MobileNumber;
use App\Services\Identity\TenantInvitationService;
use App\Services\NameCase;
use App\Services\OnboardingSections;
use App\Services\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/*
 * Names are written with a capital on every word and mobile numbers of Indian clients have ten digits, wherever they are
 * entered (owner, 2026-12-20). The candidate's own form is in InformationSheetTest.
 */
test('a person\'s name has a capital on every word and the rest small', function (?string $typed, ?string $name): void {
    expect(NameCase::person($typed))->toBe($name);
})->with([
    'three words' => ['ASHA kumari verma', 'Asha Kumari Verma'],
    'spaces around and between' => ['  ravi   KUMAR ', 'Ravi Kumar'],
    'initials' => ['a.k. sharma', 'A.K. Sharma'],
    'an apostrophe' => ["d'souza", "D'Souza"],
    'a hyphen' => ['anne-marie', 'Anne-Marie'],
    'letters with accents' => ['émile ZOLA', 'Émile Zola'],
    'a script without capitals' => ['सूर्य प्रकाश', 'सूर्य प्रकाश'],
    'nothing' => [' ', null],
]);

test('a company or job title keeps the capitals it is spelled with', function (string $typed, string $name): void {
    expect(NameCase::words($typed))->toBe($name);
})->with([
    ['infosys limited', 'Infosys Limited'],
    ['TCS', 'TCS'],
    ['HR executive', 'HR Executive'],
    ['bank of india', 'Bank of India'],
    ['sales/marketing head', 'Sales/Marketing Head'],
    ['booking.com', 'booking.com'],
    ['iOS developer', 'iOS Developer'],
]);

test('a contact may have a landline, a candidate needs a mobile number', function (): void {
    $passes = fn (string $number, bool $orLandline): bool => Validator::make(['number' => $number], ['number' => new MobileNumber($orLandline)])->passes();

    expect($passes('011 2612 3456', false))->toBeFalse()
        ->and($passes('011 2612 3456', true))->toBeTrue()
        ->and($passes('98100', true))->toBeFalse()
        ->and($passes('98100 00011', false))->toBeTrue();

    TenantContext::current()->requireTenant()->update(['country' => 'AE']);
    expect($passes('04 123 4567', true))->toBeTrue()
        ->and($passes('04 123', true))->toBeFalse()
        ->and($passes('04 123 4567', false))->toBeFalse();
});

describe('for staff', function (): void {
    beforeEach(function (): void {
        $this->seed(RolePermissionSeeder::class);
        $this->user = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
        actingAs($this->user);
    });

    test('the candidate form puts names right, keeps the number as ten digits and refuses a shorter one', function (): void {
        $form = fn (array $typed) => Livewire::test(CreateCandidate::class)
            ->fillForm(completeCandidateFormData(['source_id' => CandidateSource::factory()->create()->id, ...$typed]))
            ->call('create');

        $form(['mobile' => '98100'])->assertHasFormErrors(['mobile']);
        $form(['full_name' => 'asha KUMARI verma', 'mobile' => '+91 98100 00022', 'current_company' => 'example travels'])->assertHasNoFormErrors();

        expect(Candidate::query()->sole())->full_name->toBe('Asha Kumari Verma')->mobile->toBe('9810000022')->current_company->toBe('Example Travels');
    });

    test('a number from before the check does not stand in the way of another change', function (): void {
        $employee = Employee::factory()->create(['first_name' => 'Ravi', 'mobile' => '12345']);

        Livewire::test(EditEmployee::class, ['record' => $employee->getRouteKey()])
            ->fillForm(['first_name' => 'RAVI kant', 'last_name' => 'sharma'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($employee->fresh())->first_name->toBe('Ravi Kant')->last_name->toBe('Sharma')->mobile->toBe('12345');

        Livewire::test(EditEmployee::class, ['record' => $employee->getRouteKey()])
            ->fillForm(['mobile' => '54321'])->call('save')->assertHasFormErrors(['mobile']);
    });

    test('an invited member\'s name is put right', function (): void {
        $invitation = app(TenantInvitationService::class)->inviteOwner('owner@example.test', 'PRIYA nair');

        expect($invitation->name)->toBe('Priya Nair');
    });
});

test('joining details are kept with names put right and whole phone numbers', function (): void {
    $family = OnboardingSections::tidy('family', [['name' => 'ramesh CHAND verma', 'relation' => 'father', 'phone' => '+91 98100 00033']]);

    expect($family[0])->toMatchArray(['name' => 'Ramesh Chand Verma', 'relation' => 'father', 'phone' => '9810000033'])
        ->and(OnboardingSections::tidy('previous_employment', [['employer' => 'TCS', 'designation' => 'senior executive']])[0])->toMatchArray(['employer' => 'TCS', 'designation' => 'Senior Executive'])
        ->and(Validator::make(['family' => [['phone' => '98100']]], OnboardingSections::rules('family'))->errors()->first('family.0.phone'))->toBe('Enter a 10-digit phone number, a landline with its area code.');
});
