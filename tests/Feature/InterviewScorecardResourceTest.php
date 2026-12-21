<?php

use App\Filament\Resources\InterviewScorecards\InterviewScorecardResource;
use App\Filament\Resources\InterviewScorecards\Pages\CreateInterviewScorecard;
use App\Filament\Resources\InterviewScorecards\Pages\EditInterviewScorecard;
use App\Filament\Resources\InterviewScorecards\Pages\ListInterviewScorecards;
use App\Models\InterviewScorecard;
use App\Models\RecruitmentSetting;
use App\Models\RecruitmentSettingChange;
use App\Models\User;
use App\Services\InterviewRatings\InterviewScorecardService;
use App\Services\MasterDataLifecycleService;
use Database\Seeders\RecruitmentReferenceDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->create()->assignRole('chro');
    actingAs($this->admin);
    $this->undoRepeaterFake = Repeater::fake();
});

afterEach(fn () => ($this->undoRepeaterFake)());

test('an admin sets up a round type with its own factors and weightage', function (): void {
    Livewire::test(CreateInterviewScorecard::class)
        ->fillForm([
            'name' => 'Hiring Manager Round',
            'weight' => 70,
            'pass_percent' => 50,
            'factors' => [
                ['name' => 'Job Knowledge', 'weight' => 65, 'description' => 'Can do the work from day one'],
                ['name' => 'Ownership', 'weight' => 35, 'description' => null],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $scorecard = InterviewScorecard::query()->sole();

    expect($scorecard->only(['name', 'weight', 'pass_percent', 'is_default', 'is_active']))->toBe(['name' => 'Hiring Manager Round', 'weight' => 70, 'pass_percent' => 50, 'is_default' => true, 'is_active' => true])
        ->and($scorecard->factorSummary())->toBe('Job Knowledge 65% · Ownership 35%')
        ->and(InterviewScorecardResource::getNavigationGroup())->toBe('Templates & Setup');
});

test('the weightage of the factors must add up to exactly 100%', function (int $first, int $second): void {
    Livewire::test(CreateInterviewScorecard::class)
        ->fillForm(['name' => 'HR Round', 'weight' => 50, 'factors' => [['name' => 'A', 'weight' => $first], ['name' => 'B', 'weight' => $second]]])
        ->call('create')
        ->assertHasFormErrors(['factors']);

    expect(InterviewScorecard::query()->exists())->toBeFalse();
})->with(['too little' => [50, 49], 'too much' => [50, 51]]);

test('the service refuses factors a form could not send', function (array $data, string $message): void {
    InterviewScorecard::factory()->create(['name' => 'Taken']);

    expect(fn () => app(InterviewScorecardService::class)->create($this->admin, ['name' => 'Round', 'weight' => 50, 'factors' => [['name' => 'A', 'weight' => 100]], ...$data]))->toThrow(DomainException::class, $message);
})->with([
    'weightage not adding up' => [['factors' => [['name' => 'A', 'weight' => 90]]], 'adds up to 90%'],
    'a factor listed twice' => [['factors' => [['name' => 'A', 'weight' => 50], ['name' => ' a ', 'weight' => 50]]], 'only once'],
    'no factors' => [['factors' => []], 'between 1 and 15'],
    'a factor without a name' => [['factors' => [['name' => '', 'weight' => 100]]], 'needs a name'],
    'a negative weightage' => [['factors' => [['name' => 'A', 'weight' => 120], ['name' => 'B', 'weight' => -20]]], 'from 1 to 100'],
    'no weightage in the final rating' => [['weight' => 0], 'from 1 to 100'],
    'a name already used' => [['name' => 'taken'], 'already a round type'],
]);

test('weightage can be shared equally over the factors', function (): void {
    Livewire::test(CreateInterviewScorecard::class)
        ->fillForm(['name' => 'Panel', 'weight' => 50, 'factors' => [['name' => 'A', 'weight' => 1], ['name' => 'B', 'weight' => 1], ['name' => 'C', 'weight' => 1]]])
        ->callAction(TestAction::make('shareEqually')->schemaComponent('factors'))
        ->call('create')
        ->assertHasNoFormErrors();

    expect(InterviewScorecard::query()->sole()->factorSummary())->toBe('A 34% · B 33% · C 33%');
});

test('a renamed factor stays the same factor', function (): void {
    $scorecard = InterviewScorecard::factory()->rating(['Communication' => 60, 'Attitude' => 40])->create();

    Livewire::test(EditInterviewScorecard::class, ['record' => $scorecard->getRouteKey()])
        ->fillForm(['factors' => [
            ['key' => 'communication', 'name' => 'Spoken English', 'weight' => 60],
            ['key' => 'attitude', 'name' => 'Attitude', 'weight' => 40],
        ]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(collect($scorecard->fresh()->factors)->pluck('name', 'key')->all())->toBe(['communication' => 'Spoken English', 'attitude' => 'Attitude']);
});

test('the pass mark is set from the same page, with a reason that is kept', function (): void {
    Livewire::test(ListInterviewScorecards::class)
        ->assertSee('No pass mark set')
        ->callAction('passMark', ['interview_pass_percent' => 60, 'reason' => ''])
        ->assertHasFormErrors(['reason' => 'required']);

    Livewire::test(ListInterviewScorecards::class)
        ->callAction('passMark', ['interview_pass_percent' => 60, 'reason' => 'Agreed with the hiring team'])
        ->assertHasNoFormErrors()
        ->assertSee('Pass mark: 60%');

    expect(RecruitmentSetting::get('interview_pass_percent', 0))->toBe(60)
        ->and(RecruitmentSettingChange::query()->where('key', 'interview_pass_percent')->sole()->reason)->toBe('Agreed with the hiring team');
});

test('one round type is the default, and it cannot be put out of use', function (): void {
    $old = InterviewScorecard::factory()->default()->create(['name' => 'Old']);
    $new = InterviewScorecard::factory()->create(['name' => 'New']);

    Livewire::test(ListInterviewScorecards::class)->callAction(TestAction::make('makeDefault')->table($new));

    expect(InterviewScorecard::query()->where('is_default', true)->sole()->is($new))->toBeTrue()
        ->and($old->fresh()->is_default)->toBeFalse()
        ->and(fn () => app(MasterDataLifecycleService::class)->deactivate($this->admin, $new->fresh(), 'Not used'))->toThrow(DomainException::class, 'default');
});

test('only settings.manage opens or changes interview ratings', function (): void {
    $scorecard = InterviewScorecard::factory()->create();
    $recruiter = User::factory()->create()->assignRole('recruiter');
    actingAs($recruiter);

    $this->get(InterviewScorecardResource::getUrl())->assertForbidden();

    expect(fn () => app(InterviewScorecardService::class)->update($recruiter, $scorecard, ['name' => 'Mine']))->toThrow(AuthorizationException::class);
});

test('a new organisation starts with different factors for the HR and the hiring manager round, and seeding again changes nothing', function (): void {
    $this->seed(RecruitmentReferenceDataSeeder::class);
    $hr = InterviewScorecard::findByName('hr round');
    app(InterviewScorecardService::class)->update($this->admin, $hr, ['name' => 'HR Round', 'weight' => 20, 'factors' => [['name' => 'Attitude', 'weight' => 100]]]);
    $this->seed(RecruitmentReferenceDataSeeder::class);

    expect(InterviewScorecard::query()->active()->pluck('name')->all())->toBe(['General Interview', 'HR Round', 'Hiring Manager Round', 'Sales Round', 'Operations Round', 'Final Round'])
        ->and(InterviewScorecard::fallback()->name)->toBe('General Interview')
        ->and($hr->fresh()->factorSummary())->toBe('Attitude 100%')
        ->and(InterviewScorecard::query()->get()->every(fn (InterviewScorecard $scorecard): bool => array_sum(array_column($scorecard->factors, 'weight')) === 100))->toBeTrue();
});
