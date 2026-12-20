<?php

use App\Enums\CandidateStage;
use App\Enums\CommunicationChannel;
use App\Enums\EmployeeStatus;
use App\Enums\InformationSheetStatus;
use App\Enums\RequisitionStatus;
use App\Enums\SalaryBasis;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\Candidates\Pages\ViewCandidate;
use App\Filament\Resources\InformationSheets\InformationSheetResource;
use App\Filament\Resources\InformationSheets\Pages\ListInformationSheets;
use App\Filament\Resources\InformationSheets\Pages\ViewInformationSheet;
use App\Jobs\SendInformationSheetSmsJob;
use App\Mail\CandidateInformationSheetLink;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateSource;
use App\Models\Employee;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use App\Services\InformationSheets\InformationSheetFields;
use App\Services\InformationSheets\InformationSheetLinks;
use App\Services\Tenancy\TenantUnavailable;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/*
 * The information form a candidate fills in on their phone from a recruiter's link (owner, 2026-12-19): each recruiter
 * has their own link and gets only their own candidates, freshers are not asked about work, and the photo and signature
 * come with it.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-19T09:00:00Z'));
    $this->seed(RolePermissionSeeder::class);
});

function informationSheetRecruiter(string $role = 'recruiter'): User
{
    return User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole($role);
}

function informationSheetPosition(Employee $recruiter, RequisitionStatus $status = RequisitionStatus::Open): RecruitmentRequisition
{
    $requisition = lifecycleFixture(fn () => RecruitmentRequisition::factory()->create(['status' => $status]));
    $requisition->recruiters()->attach($recruiter);

    return $requisition;
}

/**
 * What the form sends for somebody with two jobs.
 *
 * @param  array<string, mixed>  $change
 * @return array<string, mixed>
 */
function informationSheetAnswers(array $change = []): array
{
    $address = ['line' => '12 Residency Road', 'city' => 'Bengaluru', 'state' => 'Karnataka', 'pin' => '560025'];

    return [
        'submission_key' => (string) str()->uuid(),
        'full_name' => 'Asha Verma',
        'mobile' => '+91 98100 00011',
        'alternate_mobile' => '',
        'email' => 'Asha.Verma@example.com',
        'dob' => ['d' => '18', 'm' => '4', 'y' => '1996'],
        'marital_status' => 'Single',
        'living_with' => 'Family',
        'position' => 'other',
        'position_other' => 'Travel Consultant',
        'source' => CandidateSource::factory()->create(['code' => 'naukri-'.uniqid(), 'is_active' => true])->code,
        'expected_salary' => '42,000',
        'experience' => 'experienced',
        'notice_period_days' => '30',
        'jobs' => [
            ['company' => 'Sample Tours', 'designation' => 'Trainee', 'from' => ['m' => '6', 'y' => '2021'], 'to' => ['m' => '11', 'y' => '2022'], 'reason' => 'Better salary', 'salary' => '22,000'],
            ['company' => 'Example Travels', 'designation' => 'Travel Consultant', 'from' => ['m' => '1', 'y' => '2023'], 'current' => '1', 'reason' => 'Better opportunity', 'salary' => '35,000'],
        ],
        'references' => [['name' => 'Meera Nair', 'relationship' => 'Reporting manager', 'company' => 'Example Travels', 'mobile' => '9810000012']],
        'qualification' => 'Graduate',
        'education' => [
            '10th' => ['institute' => 'Example High School', 'marks' => '82%', 'year' => '2012'],
            '12th' => ['course' => 'Commerce', 'institute' => 'Example High School', 'marks' => '76.5', 'year' => '2014'],
            'Graduation' => ['course' => 'B.Com', 'institute' => 'Example College', 'marks' => '7.8 CGPA', 'year' => '2017'],
        ],
        'family' => [
            'father' => ['name' => 'Ramesh Verma', 'occupation' => 'Retired'],
            'mother' => ['name' => 'Sunita Verma', 'occupation' => 'Homemaker'],
        ],
        'address' => ['present' => $address],
        'same_address' => '1',
        'photo' => UploadedFile::fake()->image('photo.jpg', 480, 640),
        'signature' => UploadedFile::fake()->image('signature.png', 600, 200),
        'privacy_consent' => '1',
        ...$change,
    ];
}

/**
 * The same person without any work experience: the form sends none of the work fields.
 *
 * @param  array<string, mixed>  $change
 * @return array<string, mixed>
 */
function informationSheetFresher(array $change = []): array
{
    return Arr::except(informationSheetAnswers(['experience' => 'fresher', ...$change]), ['jobs', 'references', 'notice_period_days']);
}

function informationSheetLink(Employee $recruiter): string
{
    return app(InformationSheetLinks::class)->forRecruiter($recruiter);
}

describe('the recruiter\'s own link', function (): void {
    test('every recruiter has one link of their own, and it stays the same', function (): void {
        [$asha, $vikram] = Employee::factory()->count(2)->create();

        expect(informationSheetLink($asha))->toBe(informationSheetLink($asha->fresh()))
            ->and(informationSheetLink($asha))->not->toBe(informationSheetLink($vikram));
    });

    test('the form opens on a phone without signing in, names the recruiter and lists only their open positions', function (): void {
        $recruiter = Employee::factory()->create();
        $mine = informationSheetPosition($recruiter);
        $closed = informationSheetPosition($recruiter, RequisitionStatus::Closed);
        $someoneElses = informationSheetPosition(Employee::factory()->create());

        $this->get(informationSheetLink($recruiter))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('name="viewport"', false)
            ->assertSee($recruiter->fullName())
            ->assertSee("value=\"{$mine->code}\"", false)
            ->assertDontSee($closed->code)
            ->assertDontSee($someoneElses->code);
    });

    test('it stops working when the recruiter has left', function (): void {
        $recruiter = Employee::factory()->create();
        $link = informationSheetLink($recruiter);
        lifecycleFixture(fn () => $recruiter->update(['status' => EmployeeStatus::Inactive]));

        $this->get($link)->assertNotFound();
        $this->postJson($link, informationSheetAnswers())->assertNotFound();
        expect(CandidateInformationSheet::query()->count())->toBe(0);
    });

    test('a link of one organisation does not open in another', function (): void {
        $link = informationSheetLink(Employee::factory()->create());

        $this->get(str_replace('/acme/', '/other/', $link))->assertNotFound();
    });
});

describe('a filled form', function (): void {
    test('becomes the recruiter\'s candidate, applied to the position they chose, with the recruiter told', function (): void {
        $user = informationSheetRecruiter();
        $position = informationSheetPosition($user->employee);

        $this->postJson(informationSheetLink($user->employee), informationSheetAnswers(['position' => $position->code, 'position_other' => null]))
            ->assertCreated()
            ->assertJsonPath('redirect', route('portal.form.done', ['code' => $user->employee->fresh()->form_code]));

        $sheet = CandidateInformationSheet::query()->sole();
        $candidate = Candidate::query()->sole();
        $application = CandidateApplication::query()->sole();

        expect($sheet)->recruiter_id->toBe($user->employee_id)->candidate_id->toBe($candidate->id)->status()->toBe(InformationSheetStatus::Received)
            ->and($candidate)
            ->full_name->toBe('Asha Verma')
            ->mobile->toBe('9810000011')
            ->email->toBe('asha.verma@example.com')
            ->created_by->toBe($user->employee_id)
            ->current_company->toBe('Example Travels')
            ->current_designation->toBe('Travel Consultant')
            ->qualification->toBe('B.Com')
            ->current_city->toBe('Bengaluru')
            ->notice_period_days->toBe(30)
            ->expected_salary_basis->toBe(SalaryBasis::MonthlyCtc)
            ->and((float) $candidate->expected_salary)->toBe(42000.0)
            ->and((float) $candidate->current_salary)->toBe(35000.0)
            ->and($application)->requisition_id->toBe($position->id)->recruiter_id->toBe($user->employee_id)->current_stage->toBe(CandidateStage::Sourced)
            ->and($user->notifications()->sole()->data['title'])->toBe('[Candidates] Information form received');
    });

    test('keeps what was written encrypted, and the photo, signature and resume as private files', function (): void {
        $recruiter = Employee::factory()->create();

        $this->postJson(informationSheetLink($recruiter), informationSheetAnswers(['resume' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf')]))->assertCreated();

        $sheet = CandidateInformationSheet::query()->sole();
        $folder = "tenants/{$this->tenant->id}/information-sheets/{$sheet->public_id}/";
        expect([$sheet->photo_path, $sheet->signature_path, $sheet->resume_path])->each->toStartWith($folder)
            ->and($sheet->candidate->resume_path)->toBe($sheet->resume_path)
            ->and((string) DB::table('candidate_information_sheets')->value('details_encrypted'))->not->toContain('Residency')
            ->and(AuditLog::query()->pluck('changes')->toJson())->not->toContain('Residency')
            ->and($sheet->toArray())->not->toHaveKey('details_encrypted');
        Storage::disk('local')->assertExists([$sheet->photo_path, $sheet->signature_path, $sheet->resume_path]);
    });

    test('lists the jobs latest first and reads the marks however they were typed', function (): void {
        $this->postJson(informationSheetLink(Employee::factory()->create()), informationSheetAnswers())->assertCreated();

        $details = CandidateInformationSheet::query()->sole()->details();

        expect(array_column($details['employment'], 'company'))->toBe(['Example Travels', 'Sample Tours'])
            ->and($details['employment'][0]['to'])->toBeNull()
            ->and(array_column($details['education'], 'marks'))->toEqual([82, 76.5, 7.8])
            ->and($details['address']['permanent'])->toBe($details['address']['present'])
            ->and($details['job']['position'])->toBe('Travel Consultant');
    });

    test('sent twice after a lost reply is one form and one candidate', function (): void {
        $link = informationSheetLink(Employee::factory()->create());
        $key = (string) str()->uuid();

        $this->postJson($link, informationSheetAnswers(['submission_key' => $key]))->assertCreated();
        $this->postJson($link, informationSheetAnswers(['submission_key' => $key]))->assertCreated();

        expect(CandidateInformationSheet::query()->count())->toBe(1)->and(Candidate::query()->count())->toBe(1);
    });

    test('from a fresher needs no jobs, references or notice period, and none are kept', function (): void {
        $this->postJson(informationSheetLink(Employee::factory()->create()), informationSheetFresher())->assertCreated();

        $details = CandidateInformationSheet::query()->sole()->details();
        expect($details)->is_fresher->toBeTrue()->employment->toBe([])->references->toBe([])
            ->and(Candidate::query()->sole())->current_company->toBe('Fresher')->notice_period_days->toBe(0)->current_salary->toBeNull();
    });

    test('from somebody with experience needs a job and a professional reference', function (): void {
        $this->postJson(informationSheetLink(Employee::factory()->create()), informationSheetAnswers(['jobs' => [], 'references' => [], 'notice_period_days' => '']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['jobs' => 'Please fill this in.', 'references' => 'Please fill this in.', 'notice_period_days' => 'Please fill this in.']);

        expect(CandidateInformationSheet::query()->count())->toBe(0);
    });

    test('is refused with a message beside the question', function (array $change, string $field, string $message): void {
        $answers = informationSheetAnswers();
        foreach ($change as $path => $value) {
            data_set($answers, $path, $value);
        }

        $this->postJson(informationSheetLink(Employee::factory()->create()), $answers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field => $message]);

        expect(Candidate::query()->count())->toBe(0);
    })->with([
        'a short mobile number' => [['mobile' => '98100'], 'mobile', 'Enter a 10-digit mobile number.'],
        'the same number twice' => [['alternate_mobile' => '9810000011'], 'alternate_mobile', 'Enter a number other than your own, or leave this empty.'],
        'a date that does not exist' => [['dob' => ['d' => '31', 'm' => '2', 'y' => '1996']], 'date_of_birth', 'Please check your date of birth.'],
        'a job that ended before it began' => [['jobs.0.to' => ['m' => '1', 'y' => '2021']], 'jobs.0.to', 'The end cannot be before the start.'],
        'a job from the future' => [['jobs.1.from' => ['m' => '1', 'y' => '2027']], 'jobs.1.from', 'Please check the start month and year.'],
        'a married person without a husband or wife' => [['marital_status' => 'Married'], 'family.spouse.name', 'Please fill this in.'],
        'a permanent address left out' => [['same_address' => '0'], 'address.permanent.line', 'Please fill this in.'],
        'a short PIN code' => [['address.present.pin' => '5600'], 'address.present.pin', 'The PIN code has 6 digits.'],
        'a position the recruiter does not have' => [['position' => 'REQ-2026-999999'], 'position', 'Please choose one from the list.'],
        'no photo' => [['photo' => null], 'photo', 'Please take your photo.'],
        'no signature' => [['signature' => null], 'signature', 'Please sign in the box.'],
        'a photo that is not a picture' => [['photo' => UploadedFile::fake()->create('photo.jpg', 10, 'application/pdf')], 'photo', 'This photo cannot be used. Please take it again.'],
        'no consent' => [['privacy_consent' => null], 'privacy_consent', 'Please tick this box to send the form.'],
    ]);

    test('from a robot that fills in the hidden box is refused', function (): void {
        $this->postJson(informationSheetLink(Employee::factory()->create()), informationSheetAnswers(['website' => 'https://spam.example']))
            ->assertUnprocessable()->assertJsonValidationErrorFor('website');
    });
});

describe('months', function (): void {
    test('both months count, and a job not left runs until this month', function (string $from, ?string $to, int $months): void {
        expect(InformationSheetFields::months($from, $to))->toBe($months);
    })->with([
        'January to March' => ['2025-01', '2025-03', 3],
        'one month' => ['2025-05', '2025-05', 1],
        'over a new year' => ['2021-06', '2022-11', 18],
        'until now' => ['2026-01', null, 12],
    ]);

    test('a month worked in two jobs counts once', function (): void {
        $jobs = [['from' => '2025-01', 'to' => '2025-06'], ['from' => '2025-04', 'to' => '2025-12']];

        expect(InformationSheetFields::totalMonths($jobs))->toBe(12);
    });
});

describe('a form sent to one person', function (): void {
    test('is emailed, and comes back tied to the request with the recruiter\'s position and source', function (): void {
        Mail::fake();
        $user = informationSheetRecruiter();
        $position = informationSheetPosition($user->employee);
        $source = CandidateSource::factory()->create(['is_active' => true]);
        actingAs($user);

        Livewire::test(ListInformationSheets::class)
            ->callAction('sendForm', ['full_name' => 'Asha Verma', 'mobile' => '098100 00011', 'email' => 'asha@example.com', 'requisition_id' => $position->id, 'source_id' => $source->id, 'channels' => ['email']])
            ->assertHasNoFormErrors()
            ->assertNotified('Form sent to Asha Verma')
            ->assertActionMounted('shareForm');

        $sheet = CandidateInformationSheet::query()->sole();
        $link = app(InformationSheetLinks::class)->forSheet($sheet);
        Mail::assertQueued(CandidateInformationSheetLink::class, fn (CandidateInformationSheetLink $mail): bool => $mail->hasTo('asha@example.com') && str_contains($mail->render(), e($link)));
        expect($sheet)->recruiter_id->toBe($user->employee_id)->mobile->toBe('9810000011')->status()->toBe(InformationSheetStatus::Waiting);

        auth()->logout();
        $this->get($link)->assertOk()->assertSee('value="Asha Verma"', false)->assertSee('value="9810000011"', false)
            ->assertDontSee('name="position"', false)->assertDontSee('name="source"', false);
        $this->postJson($link, Arr::except(informationSheetAnswers(), ['position', 'position_other', 'source']))->assertCreated();

        expect($sheet->refresh())->status()->toBe(InformationSheetStatus::Received)
            ->and($sheet->candidate->source_id)->toBe($source->id)
            ->and($sheet->candidateApplication->requisition_id)->toBe($position->id);
        $this->get($link)->assertOk()->assertDontSee('id="information-form"', false);
        $this->postJson($link, informationSheetAnswers())->assertConflict();
        expect(CandidateInformationSheet::query()->count())->toBe(1);
    });

    test('a link that ran out or was changed opens the recruiter\'s own form, with nothing about the person', function (): void {
        $sheet = CandidateInformationSheet::factory()->expired()->create();
        $live = CandidateInformationSheet::factory()->create(['recruiter_id' => $sheet->recruiter_id]);
        $links = app(InformationSheetLinks::class);

        foreach ([$links->forSheet($sheet), substr($links->forSheet($live), 0, -2).'zz', substr($links->forSheet($live), 0, -2).'00'] as $link) {
            $this->get($link)->assertOk()->assertDontSee($sheet->full_name)->assertDontSee($live->full_name)->assertSee('name="position"', false);
        }
    });

    test('is texted through the configured provider', function (): void {
        config(['services.twilio' => ['sid' => 'AC1', 'token' => 'tok', 'from' => '+15550001111'], 'communications.default_country_code' => '91']);
        Http::preventStrayRequests();
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM1', 'status' => 'queued'], 201)]);
        $recruiter = Employee::factory()->create();

        $sheet = app(InformationSheetLinks::class)->send($recruiter, ['full_name' => 'Asha Verma', 'mobile' => '9810000011'], [CommunicationChannel::Sms]);

        Http::assertSent(fn ($request): bool => $request['To'] === '+919810000011' && str_contains($request['Body'], app(InformationSheetLinks::class)->forSheet($sheet)));
    });

    test('tells the recruiter when the text message could not be sent', function (): void {
        $user = informationSheetRecruiter();
        $sheet = CandidateInformationSheet::factory()->create(['recruiter_id' => $user->employee_id]);

        // Held back only because the organisation is paused: it goes out later, so there is nothing to tell.
        (new SendInformationSheetSmsJob($sheet->id))->failed(new TenantUnavailable('paused'));
        expect($user->notifications()->count())->toBe(0);

        (new SendInformationSheetSmsJob($sheet->id))->failed(new RuntimeException('refused'));

        expect($user->notifications()->sole()->data['title'])->toBe('[Candidates] Text message not sent');
    });

    test('is not promised by text message when none is set up', function (): void {
        config(['services.twilio' => ['sid' => null, 'token' => null, 'from' => null]]);
        Queue::fake([SendInformationSheetSmsJob::class]);

        expect(fn () => app(InformationSheetLinks::class)->send(Employee::factory()->create(), ['full_name' => 'Asha', 'mobile' => '9810000011'], [CommunicationChannel::Sms]))
            ->toThrow(DomainException::class, 'Text messages are not set up yet');
        expect(CandidateInformationSheet::query()->count())->toBe(0);
        Queue::assertNothingPushed();
    });

    test('can be sent again with the same link and its full time', function (): void {
        Mail::fake();
        $user = informationSheetRecruiter();
        $sheet = CandidateInformationSheet::factory()->expired()->create(['recruiter_id' => $user->employee_id]);
        $link = app(InformationSheetLinks::class)->forSheet($sheet);
        actingAs($user);

        Livewire::test(ViewInformationSheet::class, ['record' => $sheet->getRouteKey()])
            ->callAction('sendAgain', ['channels' => ['email']])->assertNotified("Form sent to {$sheet->full_name}");

        Mail::assertQueued(CandidateInformationSheetLink::class);
        expect($sheet->refresh())->status()->toBe(InformationSheetStatus::Waiting)
            ->and(app(InformationSheetLinks::class)->forSheet($sheet))->toBe($link);
    });

    test('from a candidate\'s page comes back to that candidate and never changes who they are', function (): void {
        Mail::fake();
        $user = informationSheetRecruiter();
        $candidate = Candidate::factory()->create(['created_by' => $user->employee_id, 'full_name' => 'Asha V', 'mobile' => '9810000099', 'email' => 'old@example.com', 'current_company' => 'Old Company']);
        actingAs($user);

        Livewire::test(ViewCandidate::class, ['record' => $candidate->getRouteKey()])
            ->callAction('sendForm', ['channels' => ['email']])->assertHasNoFormErrors()->assertNotified('Form sent to Asha V');
        auth()->logout();
        $this->postJson(app(InformationSheetLinks::class)->forSheet(CandidateInformationSheet::query()->sole()), Arr::except(informationSheetAnswers(), 'source'))->assertCreated();

        expect(Candidate::query()->sole())->full_name->toBe('Asha V')->mobile->toBe('9810000099')->email->toBe('old@example.com')->current_company->toBe('Example Travels');
    });

    test('is not sent from the list to somebody who is already a candidate the recruiter can open', function (): void {
        Mail::fake();
        $user = informationSheetRecruiter();
        Candidate::factory()->create(['created_by' => $user->employee_id, 'full_name' => 'Asha Verma', 'mobile' => '9810000011']);
        actingAs($user);

        Livewire::test(ListInformationSheets::class)
            ->callAction('sendForm', ['full_name' => 'Asha', 'mobile' => '9810000011', 'email' => 'asha@example.com', 'channels' => ['email']])
            ->assertNotified('Asha Verma is already a candidate');

        Mail::assertNothingQueued();
        expect(CandidateInformationSheet::query()->count())->toBe(0);
    });

    test('needs a mobile number or an email address', function (): void {
        actingAs(informationSheetRecruiter());

        Livewire::test(ListInformationSheets::class)
            ->callAction('sendForm', ['full_name' => 'Asha', 'mobile' => null, 'email' => null, 'channels' => []])
            ->assertHasFormErrors(['mobile' => 'required_without']);
    });
});

describe('contact details of somebody who is already a candidate', function (): void {
    test('touch nobody\'s record, and the candidate is told nothing about it', function (): void {
        $user = informationSheetRecruiter();
        $known = Candidate::factory()->create(['mobile' => '9810000011', 'current_company' => 'Old Company']);
        $before = $known->fresh()->getAttributes();

        $this->postJson(informationSheetLink($user->employee), informationSheetAnswers())
            ->assertCreated()->assertExactJson(['redirect' => route('portal.form.done', ['code' => $user->employee->fresh()->form_code])]);

        expect(CandidateInformationSheet::query()->sole())->status()->toBe(InformationSheetStatus::NeedsCheck)->matched_candidate_id->toBe($known->id)
            ->and(Candidate::query()->sole()->getAttributes())->toBe($before)
            ->and($user->notifications()->sole()->data['title'])->toBe('[Candidates] Information form needs a check');
    });

    test('are added to that candidate by somebody who may change them', function (): void {
        $user = informationSheetRecruiter();
        $known = Candidate::factory()->create(['created_by' => $user->employee_id, 'full_name' => 'Asha V']);
        $sheet = CandidateInformationSheet::factory()->needsCheck()->create(['recruiter_id' => $user->employee_id, 'matched_candidate_id' => $known->id]);
        actingAs($user);

        Livewire::test(ListInformationSheets::class)
            ->callAction(TestAction::make('addToMatched')->table($sheet))
            ->assertRedirect(CandidateResource::getUrl('view', ['record' => $known]));

        expect($sheet->refresh())->candidate_id->toBe($known->id)->matched_candidate_id->toBeNull()
            ->and($known->refresh())->full_name->toBe('Asha V')->current_company->toBe('Example Travels');
    });

    test('of another recruiter cannot be taken over by the one who got the form', function (): void {
        $user = informationSheetRecruiter();
        $known = Candidate::factory()->create(['full_name' => 'Somebody Else', 'created_by' => Employee::factory()->create()->id]);
        $sheet = CandidateInformationSheet::factory()->needsCheck()->create(['recruiter_id' => $user->employee_id, 'matched_candidate_id' => $known->id]);
        actingAs($user);

        Livewire::test(ViewInformationSheet::class, ['record' => $sheet->getRouteKey()])
            ->assertDontSee('Somebody Else')
            ->assertActionHidden('addToMatched')
            ->assertActionHidden('addAsNew');
        expect($sheet->refresh()->candidate_id)->toBeNull();
    });

    test('can be a different person, with a reason on record, for somebody with that permission', function (): void {
        $user = informationSheetRecruiter('chro');
        $sheet = CandidateInformationSheet::factory()->needsCheck()->create(['recruiter_id' => $user->employee_id]);
        $known = $sheet->matched_candidate_id;
        actingAs($user);

        Livewire::test(ViewInformationSheet::class, ['record' => $sheet->getRouteKey()])
            ->callAction('addAsNew', ['reason' => 'Brothers who share one number'])->assertNotified('Candidate created');

        expect($sheet->refresh()->candidate_id)->not->toBeNull()->not->toBe($known)
            ->and($sheet->candidate->created_by)->toBe($user->employee_id);
    });
});

describe('who sees it', function (): void {
    test('only the recruiter whose link it was, and their managers', function (): void {
        $user = informationSheetRecruiter();
        $other = informationSheetRecruiter();
        $head = informationSheetRecruiter('chro');
        $sheet = CandidateInformationSheet::factory()->received()->create(['recruiter_id' => $user->employee_id]);

        expect($user->can('view', $sheet))->toBeTrue()
            ->and($head->can('view', $sheet))->toBeTrue()
            ->and($other->can('view', $sheet))->toBeFalse();

        actingAs($other);
        Livewire::test(ListInformationSheets::class)->assertCanNotSeeTableRecords([$sheet]);
        $this->get(InformationSheetResource::getUrl('view', ['record' => $sheet]))->assertNotFound();

        actingAs($user);
        Livewire::test(ListInformationSheets::class)->assertCanSeeTableRecords([$sheet]);
    });

    test('the photo opens for the recruiter and not for another one who has its address', function (): void {
        $user = informationSheetRecruiter();
        $other = informationSheetRecruiter();
        $path = UploadedFile::fake()->image('photo.jpg')->store("tenants/{$this->tenant->id}/information-sheets/x", 'local');
        CandidateInformationSheet::factory()->received()->create(['recruiter_id' => $user->employee_id, 'photo_path' => $path]);

        actingAs($user);
        $this->get(Storage::disk('local')->temporaryUrl($path, now()->addMinutes(5)))->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        actingAs($other);
        $this->get(Storage::disk('local')->temporaryUrl($path, now()->addMinutes(5)))->assertNotFound();
    });

    test('the form\'s page and the candidate\'s page show the whole sheet with the months worked', function (): void {
        $user = informationSheetRecruiter();
        $candidate = Candidate::factory()->create(['created_by' => $user->employee_id]);
        $sheet = CandidateInformationSheet::factory()->received()->create([
            'recruiter_id' => $user->employee_id, 'candidate_id' => $candidate->id, 'full_name' => '<script>alert(1)</script>',
        ]);
        actingAs($user);

        foreach ([InformationSheetResource::getUrl('view', ['record' => $sheet]), CandidateResource::getUrl('view', ['record' => $candidate])] as $page) {
            $this->get($page)
                ->assertOk()
                ->assertSeeInOrder(['Example Travels', 'Jan 2023', 'Present', '48', 'Sample Tours', 'Jun 2021', 'Nov 2022', '18'])
                ->assertSeeInOrder(['Meera Nair', 'Reporting manager'])
                ->assertSee('Signed on')
                ->assertDontSee('<script>alert(1)</script>', false);
        }
    });

    test('the list filters by where a form stands', function (InformationSheetStatus $status, string $state): void {
        $user = informationSheetRecruiter('chro');
        $sheets = collect(['waiting' => CandidateInformationSheet::factory(), 'expired' => CandidateInformationSheet::factory()->expired(), 'needsCheck' => CandidateInformationSheet::factory()->needsCheck(), 'received' => CandidateInformationSheet::factory()->received()])
            ->map(fn ($factory) => $factory->create());
        actingAs($user);

        Livewire::test(ListInformationSheets::class)
            ->filterTable('status', $status->value)
            ->assertCanSeeTableRecords([$sheets[$state]])
            ->assertCanNotSeeTableRecords($sheets->except($state)->values());
    })->with([
        'waiting' => [InformationSheetStatus::Waiting, 'waiting'],
        'expired' => [InformationSheetStatus::Expired, 'expired'],
        'check needed' => [InformationSheetStatus::NeedsCheck, 'needsCheck'],
        'received' => [InformationSheetStatus::Received, 'received'],
    ]);

    test('a login without an employee record has no link and is told why', function (): void {
        actingAs(User::factory()->create()->assignRole('chro'));

        Livewire::test(ListInformationSheets::class)->assertActionHidden('sendForm')->assertActionHidden('myFormLink')->assertSee('not linked to an employee');
    });

    test('the recruiter copies their own link from the list', function (): void {
        $user = informationSheetRecruiter();
        actingAs($user);

        Livewire::test(ListInformationSheets::class)->mountAction('myFormLink')->assertSchemaStateSet(['link' => informationSheetLink($user->employee)]);
    });
});

describe('names', function (): void {
    test('are kept with a capital on every word, however they were typed', function (): void {
        $this->postJson(informationSheetLink(Employee::factory()->create()), informationSheetAnswers([
            'full_name' => 'ASHA  kumari verma',
            'family' => ['father' => ['name' => 'ramesh CHAND verma', 'occupation' => 'Retired'], 'mother' => ['name' => 'SUNITA VERMA', 'occupation' => 'Homemaker']],
            'relatives' => [['relation' => InformationSheetFields::OTHER_RELATIONS[0], 'name' => 'rohan verma', 'occupation' => 'Business']],
            'references' => [['name' => 'meera NAIR', 'relationship' => 'Reporting manager', 'company' => 'TCS', 'mobile' => '9810000012']],
            'position_other' => 'travel consultant',
            'address' => ['present' => ['line' => '12 residency road', 'city' => 'BENGALURU', 'state' => 'Karnataka', 'pin' => '560025']],
        ]))->assertCreated();

        $sheet = CandidateInformationSheet::query()->sole();
        $details = $sheet->details();

        expect($sheet->full_name)->toBe('Asha Kumari Verma')
            ->and($sheet->candidate->full_name)->toBe('Asha Kumari Verma')
            ->and(array_column($details['family'], 'name'))->toBe(['Ramesh Chand Verma', 'Sunita Verma', 'Rohan Verma'])
            ->and($details['references'][0])->toMatchArray(['name' => 'Meera Nair', 'company' => 'TCS'])
            ->and($details['job']['position'])->toBe('Travel Consultant')
            ->and($details['address']['present'])->toMatchArray(['line' => '12 Residency Road', 'city' => 'Bengaluru']);
    });
});

describe('the code texted to the mobile number', function (): void {
    beforeEach(function (): void {
        config(['services.twilio' => ['sid' => 'AC1', 'token' => 'tok', 'from' => '+15550001111']]);
        Http::preventStrayRequests();
        $this->link = informationSheetLink(Employee::factory()->create());
    });

    function informationSheetTexts(int $status = 201): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM1', 'status' => 'queued'], $status)]);
    }

    function informationSheetCode(): string
    {
        preg_match('/^\d{6}/', Http::recorded()->last()[0]['Body'], $code);

        return $code[0];
    }

    test('is needed to send the form, and the recruiter reads that the number was verified', function (): void {
        informationSheetTexts();
        $this->get($this->link)->assertOk()->assertSee('data-mobile-code', false);
        $this->postJson($this->link, informationSheetAnswers())->assertUnprocessable()->assertJsonValidationErrors(['mobile' => 'Please verify this number']);

        $this->postJson("{$this->link}/mobile-code", ['mobile' => '98100 00011'])->assertOk()->assertExactJson(['sent' => true, 'proof' => null]);
        Http::assertSent(fn ($request): bool => $request['To'] === '+919810000011');
        $proof = $this->postJson("{$this->link}/mobile-code/check", ['mobile' => '+91 98100 00011', 'code' => informationSheetCode()])->assertOk()->json('proof');
        $this->postJson($this->link, informationSheetAnswers(['mobile_proof' => $proof]))->assertCreated();

        $sheet = CandidateInformationSheet::query()->sole();
        expect($sheet->details()['personal']['mobile_verified_at'])->not->toBeNull()
            ->and(AuditLog::query()->where('action', 'information_sheet_submitted')->sole()->changes)->toMatchArray(['mobile_verified' => true]);
        $this->view('filament.components.information-sheet', ['sheet' => $sheet])->assertSee('9810000011 (verified by code on');
    });

    test('proves that one number only, and nothing made up is taken for it', function (): void {
        informationSheetTexts();
        $this->postJson("{$this->link}/mobile-code", ['mobile' => '9810000011'])->assertOk();
        $proof = $this->postJson("{$this->link}/mobile-code/check", ['mobile' => '9810000011', 'code' => informationSheetCode()])->assertOk()->json('proof');

        $this->postJson($this->link, informationSheetAnswers(['mobile' => '9810000099', 'mobile_proof' => $proof]))->assertJsonValidationErrors('mobile');
        $this->postJson($this->link, informationSheetAnswers(['mobile_proof' => 'verified']))->assertJsonValidationErrors('mobile');
        $this->travel(4)->days();
        $this->postJson($this->link, informationSheetAnswers(['mobile_proof' => $proof]))->assertJsonValidationErrors('mobile');
        expect(CandidateInformationSheet::query()->count())->toBe(0);
    });

    test('works once, for ten minutes and five tries', function (Closure $spoil): void {
        informationSheetTexts();
        $this->postJson("{$this->link}/mobile-code", ['mobile' => '9810000011'])->assertOk();
        $code = informationSheetCode();
        $check = fn (string $typed) => $this->postJson("{$this->link}/mobile-code/check", ['mobile' => '9810000011', 'code' => $typed]);

        $spoil->call($this, $check, $code);

        $check($code)->assertUnprocessable()->assertJsonPath('message', 'That code is not right, or it is no longer valid. Check it, or ask for a new one.');
    })->with([
        'already used' => [function (Closure $check, string $code): void {
            $check($code)->assertOk();
        }],
        'too late' => [function (): void {
            $this->travel(11)->minutes();
        }],
        'guessed' => [function (Closure $check, string $code): void {
            foreach (range(1, 5) as $try) {
                $check($code === '000000' ? '000001' : '000000')->assertUnprocessable();
            }
        }],
    ]);

    test('is sent three times at most, to a whole mobile number only', function (): void {
        informationSheetTexts();
        $this->postJson("{$this->link}/mobile-code", ['mobile' => '98100'])->assertJsonValidationErrors(['mobile' => 'Enter a 10-digit mobile number.']);
        foreach (range(1, 3) as $time) {
            $this->postJson("{$this->link}/mobile-code", ['mobile' => '9810000011'])->assertOk();
        }

        $this->postJson("{$this->link}/mobile-code", ['mobile' => '9810000011'])->assertTooManyRequests()->assertJsonPath('message', fn (string $message): bool => str_starts_with($message, 'Too many codes were sent to this number.'));
        Http::assertSentCount(3);
    });

    test('that cannot be sent keeps nobody from applying, and the number counts as not verified', function (): void {
        informationSheetTexts(503);

        $proof = $this->postJson("{$this->link}/mobile-code", ['mobile' => '9810000011'])->assertOk()->assertJsonPath('sent', false)->json('proof');
        $this->postJson($this->link, informationSheetAnswers(['mobile_proof' => $proof]))->assertCreated();

        $sheet = CandidateInformationSheet::query()->sole();
        expect($sheet->details()['personal']['mobile_verified_at'])->toBeNull();
        $this->view('filament.components.information-sheet', ['sheet' => $sheet])->assertSee('9810000011 (not verified by code)');
    });

    test('is not asked for while text messages are not set up', function (): void {
        config(['services.twilio' => ['sid' => null, 'token' => null, 'from' => null]]);

        $this->get($this->link)->assertOk()->assertDontSee('data-mobile-code', false);
        $this->postJson("{$this->link}/mobile-code", ['mobile' => '9810000011'])->assertNotFound();
        $this->postJson($this->link, informationSheetAnswers())->assertCreated();
    });
});
