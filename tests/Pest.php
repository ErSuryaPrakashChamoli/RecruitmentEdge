<?php

use App\Enums\JoiningStatus;
use App\Http\Controllers\PrivateFileController;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateJoining;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\JoiningAssetRequest;
use App\Models\Location;
use App\Models\User;
use App\Services\CandidateOnboardingService;
use App\Services\JoiningSteps;
use App\Services\JoiningVerificationService;
use App\Services\Lifecycle\LifecycleGuard;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function (): void {
        // Phase 8.9 (P89-DQ-016): no test writes to the real storage tree (offer letters, the
        // seeded standard template, uploads), which Docker builds and developers' disks would keep.
        Storage::fake('local');
        Storage::fake('public');
        // A faked disk loses the signed private-file URL builder the application registers at boot.
        PrivateFileController::registerTemporaryUrls();
    })
    ->afterEach(function (): void {
        // Phase 8.9: the default audit actor kind is process-wide; a test that starts a command or a
        // job by hand must also finish it (CommandFinished / JobAttempted), or later tests' audit
        // rows are attributed to `console` / `queue`.
        // (Thrown rather than asserted, so a test that expects no assertions stays valid.)
        if (AuditLog::defaultActorKind() !== null) {
            throw new LogicException('A test left the audit actor kind set; finish the command or job it started.');
        }
    })
    ->in('Feature');

// Phase 8.9 (ED-10): MySQL concurrency tests commit for real (no RefreshDatabase transaction) —
// see phpunit.concurrency.xml and tests/Concurrency/Race.php.
pest()->extend(TestCase::class)
    ->in('Concurrency');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
 * P810-RC-02: JSON compared by meaning — object keys in any order (MySQL's JSON type returns them
 * in its own order, and no contract that uses this depends on it), lists in their own order,
 * scalars compared strictly. Use it only where key order is not part of the behaviour under test.
 */
expect()->extend('toBeJsonEquivalent', function (mixed $expected) {
    expect(rc02CanonicalJson($this->value))->toBe(rc02CanonicalJson($expected));

    return $this;
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * P810-RC-02: object keys sorted at every level; lists keep their order.
 */
function rc02CanonicalJson(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    $value = array_map(rc02CanonicalJson(...), $value);

    if (! array_is_list($value)) {
        ksort($value, SORT_STRING);
    }

    return $value;
}

/**
 * Phase 8.3: arranges lifecycle state a test needs as a precondition (e.g. "the requisition is
 * already closed") without going through the authoritative service. Only for fixtures — the
 * behaviour under test must still use the real service path.
 *
 * @template T
 *
 * @param  Closure(): T  $arrange
 * @return T
 */
function lifecycleFixture(Closure $arrange): mixed
{
    return LifecycleGuard::allow($arrange);
}

/**
 * For tests about what comes after it: the information form of every candidate applied from here on is already received,
 * so a first interview can be scheduled (InformationFormGate). The rule itself is tested in InformationFormBeforeInterviewTest.
 */
function informationFormsReceived(): void
{
    CandidateApplication::created(function (CandidateApplication $application): void {
        CandidateInformationSheet::factory()->received()->create([
            'candidate_id' => $application->candidate_id,
            'recruiter_id' => $application->recruiter_id,
        ]);
    });
}

/**
 * The steps before a joining count as done, for tests about something else (JoiningSteps).
 */
function joiningStepsDone(): void
{
    $steps = Mockery::mock(JoiningSteps::class, [app(CandidateOnboardingService::class), app(JoiningVerificationService::class)])->makePartial();
    $steps->shouldReceive('isReadyToConfirm')->andReturnUsing(fn (CandidateJoining $joining): bool => $joining->status === JoiningStatus::Expected);
    $steps->shouldReceive('ensureReadyToConfirm', 'ensureReadyToJoin');
    $steps->shouldReceive('beforeJoining')->andReturn([]);
    app()->instance(JoiningSteps::class, $steps);
}

/**
 * The asset team was asked for this joiner's assets and says they are ready, for tests about something else.
 */
function assetsReadyFor(CandidateJoining $joining): JoiningAssetRequest
{
    return JoiningAssetRequest::factory()->ready()->create(['candidate_joining_id' => $joining->id]);
}

/**
 * Every candidate made from now on has a document that supports their salary, for tests about something else (SalaryProofs).
 */
function salaryDocumentsOnFile(): void
{
    Candidate::created(fn (Candidate $candidate) => CandidateDocument::factory()->payProof($candidate)->create());
}

/**
 * The notices (Filament notifications) waiting to be shown to the signed-in person, oldest first. Since Filament 5.12
 * they wait in a mailbox kept in the cache, not in the session.
 *
 * @return list<array<string, mixed>>
 */
function waitingNotices(): array
{
    $mailbox = app(NotificationMailbox::class);
    $mailbox->flush();

    return array_values($mailbox->pull());
}

/**
 * A complete candidate profile for the candidate form, which requires everything a recruiter needs
 * to shortlist (owner, 2026-12-18). Override what a test is about.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function completeCandidateFormData(array $overrides = []): array
{
    return [
        'full_name' => 'Asha Verma',
        'mobile' => '9811122233',
        'email' => 'asha.verma@example.com',
        'current_city' => 'Gurugram',
        'qualification' => 'MBA',
        'current_company' => 'Acme Retail',
        'current_designation' => 'Talent Partner',
        'total_experience_years' => 4,
        'total_experience_months' => 3,
        'relevant_experience_years' => 2,
        'relevant_experience_months' => 9,
        'current_salary' => 65000,
        'current_salary_basis' => 'monthly_ctc',
        'expected_salary' => 80000,
        'expected_salary_basis' => 'monthly_ctc',
        'notice_period_days' => 30,
        'skills' => ['Sourcing', 'Boolean search'],
        'resume_path' => UploadedFile::fake()->create('asha-cv.pdf', 120, 'application/pdf'),
        ...$overrides,
    ];
}

/**
 * A complete requisition for the requisition form: location, requirements (qualification,
 * experience and budget ranges, skills), hiring manager and target joining date are required.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function completeRequisitionFormData(array $overrides = []): array
{
    return [
        'department_id' => Department::factory()->create()->id,
        'designation_id' => Designation::factory()->create()->id,
        'location_id' => Location::factory()->create()->id,
        'openings' => 1,
        'employment_type' => 'permanent',
        'priority' => 'medium',
        'qualification' => 'Any graduate',
        'experience_min' => 1,
        'experience_max' => 4,
        'salary_min' => 30000,
        'salary_max' => 45000,
        'skills' => ['Customer service', 'Excel'],
        'hiring_manager_id' => Employee::factory()->create()->id,
        'opening_date' => now()->toDateString(),
        'target_joining_date' => now()->addMonth()->toDateString(),
        ...$overrides,
    ];
}

/**
 * A member of staff who can sign in, with a role and, when given, a manager. The roles must be seeded.
 */
function staffMember(string $role, ?User $manager = null): User
{
    $employee = $manager !== null ? Employee::factory()->reportingTo($manager->employee)->create() : Employee::factory()->create();
    $user = User::factory()->create(['employee_id' => $employee->id]);
    $user->assignRole($role);

    return $user;
}

/**
 * The notices in a person's bell: text by title, without the category in front of the title, oldest first. Notices of the
 * same second come back from MySQL in any order (their ids are random), so compare several with toEqual(), which ignores
 * the order of the titles, or travel a second between them when the order is the point.
 *
 * @return array<string, string>
 */
function bellOf(User $user): array
{
    return $user->fresh()->notifications()->reorder('created_at')->get()
        ->mapWithKeys(fn (DatabaseNotification $notice): array => [preg_replace('/^\[[^\]]+\]\s*/', '', $notice->data['title']) => $notice->data['body']])
        ->all();
}

/**
 * Where the latest notice with this title leads to, or null when it has no link.
 */
function bellLinkOf(User $user, string $title): ?string
{
    return $user->fresh()->notifications()->where('data->title', 'like', "%] {$title}")->firstOrFail()->data['actions'][0]['url'] ?? null;
}

/**
 * A signature drawn in the box on the offer page, as the page sends it: a PNG in a data URL.
 */
function drawnSignature(): string
{
    $picture = imagecreatetruecolor(600, 200);
    imagefill($picture, 0, 0, (int) imagecolorallocate($picture, 255, 255, 255));
    imagesetthickness($picture, 6);
    imageline($picture, 40, 150, 300, 50, (int) imagecolorallocate($picture, 11, 31, 68));
    imageline($picture, 300, 50, 560, 140, (int) imagecolorallocate($picture, 11, 31, 68));

    ob_start();
    imagepng($picture);

    return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
}

/**
 * The same signature as a file, as OfferResponseService::accept() takes it.
 */
function drawnSignatureFile(): string
{
    $file = (string) tempnam(sys_get_temp_dir(), 'drawn-signature-');
    file_put_contents($file, base64_decode(substr(drawnSignature(), strlen('data:image/png;base64,'))));

    return $file;
}
