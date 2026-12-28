<?php

namespace Database\Seeders;

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\EmploymentType;
use App\Enums\InterviewMode;
use App\Enums\InterviewResult;
use App\Enums\JoinerAsset;
use App\Enums\OfferStatus;
use App\Enums\Priority;
use App\Enums\RequisitionStatus;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\CandidateSource;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\Location;
use App\Models\Offer;
use App\Models\RecruitmentRejectionReason;
use App\Models\RecruitmentRequisition;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CandidateJoiningService;
use App\Services\CandidateOnboardingService;
use App\Services\InformationSheets\InformationSheetLinks;
use App\Services\InformationSheets\InformationSheetService;
use App\Services\InterviewFeedbackService;
use App\Services\InterviewService;
use App\Services\JoiningAssetService;
use App\Services\JoiningVerificationService;
use App\Services\OfferService;
use App\Services\RequisitionService;
use App\Services\SequenceCodeGenerator;
use App\Services\StageTransitionService;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantStorage;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Examples of the later half of hiring for the demo tenant, after DemoTenantSeeder: one opening with a candidate at
 * each step from a booked interview to a person who has joined, and one rejected. Every step goes through the service
 * the screens use, so the history, feedback, letters and joining records are what the product itself makes.
 *
 * Refused in production. Idempotent: a demo tenant that already has an interview is left as it is.
 *
 * `php artisan db:seed --class=DemoHiringJourneySeeder`
 */
class DemoHiringJourneySeeder extends Seeder
{
    /**
     * Who is on the way, and the last step they have reached.
     *
     * @var array<string, string>
     */
    private const array PEOPLE = [
        'Ishaan Kapoor' => 'interview',
        'Divya Menon' => 'feedback',
        'Harish Kulkarni' => 'rejected',
        'Pooja Bansal' => 'selected',
        'Nikhil Desai' => 'released',
        'Tanvi Shetty' => 'accepted',
        'Manish Pillai' => 'joined',
    ];

    private const array STEPS = ['interview', 'feedback', 'selected', 'released', 'accepted', 'joined'];

    private Employee $recruiter;

    private Employee $head;

    private Employee $interviewer;

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('The demo hiring journey is never seeded in production: it holds synthetic people.');
        }

        $tenant = Tenant::query()->where('slug', (string) config('platform.demo.slug'))->first()
            ?? throw new RuntimeException('There is no demo tenant yet: run DemoTenantSeeder first.');

        TenantContext::current()->run($tenant, function (): void {
            if (Interview::query()->exists()) {
                $this->command?->info('The demo tenant already has interviews: nothing added.');

                return;
            }

            $this->recruiter = $this->employee('recruiter');
            $this->head = $this->employee('hrhead');
            $this->interviewer = $this->employee('interviewer');
            $requisition = $this->requisition();
            $number = 0;

            foreach (self::PEOPLE as $name => $reached) {
                $this->journey($this->application($requisition, $name, ++$number), $reached);
            }

            $this->command?->info('Demo hiring journey: '.count(self::PEOPLE)." candidates on {$requisition->code}.");
        });
    }

    private function employee(string $local): Employee
    {
        return Employee::query()->where('email', $local.'@'.config('platform.demo.email_domain'))->firstOrFail();
    }

    private function requisition(): RecruitmentRequisition
    {
        $owner = User::query()->whereEmailIs('owner@'.config('platform.demo.email_domain'))->firstOrFail();

        $requisition = app(RequisitionService::class)->create($owner, fn (): RecruitmentRequisition => RecruitmentRequisition::query()->create([
            'code' => app(SequenceCodeGenerator::class)->next('REQ'),
            'department_id' => Department::query()->where('code', 'TA')->value('id'),
            'designation_id' => Designation::query()->where('code', 'DSG-AM')->value('id'),
            'location_id' => Location::query()->where('code', 'HO')->value('id'),
            'openings' => 6,
            'employment_type' => EmploymentType::Permanent,
            'salary_min' => 600000,
            'salary_max' => 1200000,
            'experience_min' => 2,
            'experience_max' => 8,
            'qualification' => 'Any Graduate',
            'skills' => ['Team handling', 'Reporting', 'Communication'],
            'priority' => Priority::High,
            'manager_id' => $this->employee('manager')->id,
            'target_joining_date' => now()->addMonth()->toDateString(),
            'opening_date' => now()->toDateString(),
            'status' => RequisitionStatus::Open,
        ]));
        $requisition->recruiters()->attach($this->recruiter->id, ['assigned_at' => now()]);

        return $requisition;
    }

    private function application(RecruitmentRequisition $requisition, string $name, int $number): CandidateApplication
    {
        $codes = app(SequenceCodeGenerator::class);
        $candidate = Candidate::query()->create([
            'candidate_code' => $codes->next('CAND'),
            'full_name' => $name,
            'email' => Str::slug($name, '.').'@candidates.demo.invalid',
            'mobile' => '90001'.str_pad((string) $number, 5, '0', STR_PAD_LEFT),
            'current_city' => 'Bengaluru',
            'qualification' => 'Any Graduate',
            'total_experience' => 5,
            'relevant_experience' => 4,
            'skills' => ['Team handling', 'Reporting'],
            'source_id' => CandidateSource::query()->orderBy('id')->value('id'),
        ]);

        return CandidateApplication::query()->create([
            'application_code' => $codes->next('APP'),
            'candidate_id' => $candidate->id,
            'requisition_id' => $requisition->id,
            'recruiter_id' => $this->recruiter->id,
            'current_stage' => CandidateStage::Sourced,
            'application_date' => now()->toDateString(),
            'priority' => Priority::Medium,
            'status' => ApplicationStatus::Active,
        ]);
    }

    private function journey(CandidateApplication $application, string $reached): void
    {
        $stages = app(StageTransitionService::class);

        while ($application->current_stage !== CandidateStage::Shortlisted) {
            $stages->advance($application, $stages->nextCanonicalStage($application), $this->recruiter, 'Demo story');
            $application->refresh();
        }

        $this->fillInformationForm($application);
        $interview = $this->interview($application, isAhead: $reached === 'interview');

        if ($reached === 'interview') {
            return;
        }

        $this->rate($interview, isGood: $reached !== 'rejected');

        if ($reached === 'rejected' || ! $this->goesPast('feedback', $reached)) {
            return;
        }

        app(InterviewService::class)->selectCandidate($interview->refresh(), $this->recruiter);

        if (! $this->goesPast('selected', $reached)) {
            return;
        }

        $offer = $this->offer($application->refresh(), hasStarted: $reached === 'joined');

        if (! $this->goesPast('released', $reached)) {
            return;
        }

        app(OfferService::class)->moveTo($offer->refresh(), OfferStatus::Accepted, $this->head, 'Accepted by phone');

        if (! $this->goesPast('accepted', $reached)) {
            return;
        }

        $joinings = app(CandidateJoiningService::class);
        $joining = $application->refresh()->joining()->firstOrFail();
        $joinings->confirm($joining, $this->recruiter);
        $this->completeJoiningDetails($application->candidate, $joining);
        $this->prepareAssets($joining->refresh());
        $joinings->markJoined($joining->refresh(), actor: $this->recruiter);
    }

    /**
     * The asset team is asked for the laptop and accounts, and says they are ready.
     */
    private function prepareAssets(CandidateJoining $joining): void
    {
        $assets = app(JoiningAssetService::class);
        $request = $assets->raise($joining, $this->recruiter->user()->firstOrFail(), [
            ['asset' => JoinerAsset::Laptop->value, 'details' => null],
            ['asset' => JoinerAsset::EmailAccount->value, 'details' => null],
        ]);
        $assets->markReady($request, User::query()->whereEmailIs('owner@'.config('platform.demo.email_domain'))->firstOrFail());
    }

    /**
     * The details and documents the recruiter collects and verifies before anybody is marked as joined.
     */
    private function completeJoiningDetails(Candidate $candidate, CandidateJoining $joining): void
    {
        $recruiter = $this->recruiter->user()->firstOrFail();
        $address = ['address_line_1' => '12 Residency Road', 'city' => 'Bengaluru', 'state_code' => 'KA', 'postal_code' => '560025', 'country_code' => 'IN'];

        app(CandidateOnboardingService::class)->save($candidate, [
            'personal' => ['salutation' => 'mr', 'date_of_birth' => '1996-04-18', 'gender' => 'male', 'marital_status' => 'single', 'nationality' => 'Indian'],
            'address' => ['current' => $address, 'permanent' => $address],
            'family' => [['name' => 'Ramesh Kumar', 'relation' => 'father', 'date_of_birth' => '1965-02-11', 'gender' => 'male', 'phone' => '9000200002', 'is_dependent' => true, 'occupation' => 'Retired']],
            'emergency_contact' => [['name' => 'Ramesh Kumar', 'relation' => 'Father', 'phone' => '9000200002']],
            'education' => [['qualification' => 'B.Com', 'institution' => 'Example College', 'board_or_university' => 'Example University', 'year_started' => 2014, 'year_of_completion' => 2017, 'grade_or_score' => '7.8 CGPA', 'mode' => 'full_time', 'is_highest' => true]],
            'is_fresher' => false,
            'previous_employment' => [['employer' => 'Example Services', 'designation' => 'Team Leader', 'from_date' => '2021-06-01', 'to_date' => now()->subMonth()->toDateString(), 'location' => 'Bengaluru', 'reason_for_leaving' => 'Better opportunity']],
            'statutory' => ['pan' => 'ABCPV1234F', 'aadhaar_reference' => '999941057058'],
        ]);

        foreach ([DocumentType::IdProof, DocumentType::AddressProof, DocumentType::EducationCertificate, DocumentType::ExperienceLetter] as $type) {
            $document = $candidate->documents()->create([
                'candidate_joining_id' => $joining->id,
                'document_type' => $type,
                'file_path' => $this->picture($type->value)->store(TenantStorage::path('candidate-documents'), 'local'),
                'status' => DocumentStatus::Submitted,
            ]);
            app(JoiningVerificationService::class)->verifyDocument($document, $recruiter);
        }

        app(JoiningVerificationService::class)->verifyDetails($joining->refresh(), $recruiter);
    }

    private function goesPast(string $step, string $reached): bool
    {
        return array_search($reached, self::STEPS, true) > array_search($step, self::STEPS, true);
    }

    private function interview(CandidateApplication $application, bool $isAhead): Interview
    {
        return app(InterviewService::class)->schedule($application->refresh(), [
            'interviewer_id' => $this->interviewer->id,
            'scheduled_at' => $isAhead ? Carbon::tomorrow()->setTime(6, 0) : now()->subHours(2),
            'mode' => InterviewMode::VideoCall,
            'meeting_link' => 'https://meet.demo.invalid/'.Str::slug($application->candidate->full_name),
        ], $this->recruiter);
    }

    private function rate(Interview $interview, bool $isGood): void
    {
        $ratings = collect($interview->ratingScorecard()->snapshot()['factors'])
            ->mapWithKeys(fn (array $factor): array => [$factor['key'] => $isGood ? 4 : 2])
            ->all();

        app(InterviewFeedbackService::class)->submit($interview, [
            'recommendation' => $isGood ? 'recommend' : 'not_recommend',
            'feedback' => $isGood ? 'Clear answers and good examples of leading a team.' : 'Little experience of leading a team.',
            'ratings' => $ratings,
        ], $this->interviewer->user()->firstOrFail());

        app(InterviewService::class)->complete(
            $interview->refresh(),
            $isGood ? InterviewResult::Selected : InterviewResult::Rejected,
            $this->recruiter,
            $isGood ? null : RecruitmentRejectionReason::query()->orderBy('id')->firstOrFail(),
        );
    }

    private function offer(CandidateApplication $application, bool $hasStarted): Offer
    {
        $offers = app(OfferService::class);
        $offer = $offers->create([
            'offer_code' => app(SequenceCodeGenerator::class)->next('OFR'),
            'candidate_application_id' => $application->id,
            'offered_ctc' => 840000,
            'offer_date' => now()->toDateString(),
            'offer_expiry' => now()->addWeek()->toDateString(),
            'expected_joining_date' => $hasStarted ? now()->toDateString() : now()->addWeeks(3)->toDateString(),
        ], $this->head);

        return $offers->sendOut($offer, $this->head, emailLink: false);
    }

    /**
     * The information form, sent by the recruiter and filled in by the candidate: the first interview waits for it.
     */
    private function fillInformationForm(CandidateApplication $application): void
    {
        $candidate = $application->candidate;
        $person = ['full_name' => $candidate->full_name, 'mobile' => $candidate->mobile, 'email' => $candidate->email, 'requisition_id' => $application->requisition_id];
        $sheet = app(InformationSheetLinks::class)->send($this->recruiter, $person, [], $candidate);

        app(InformationSheetService::class)->submit($this->recruiter, $sheet, [
            ...$person,
            'aadhaar' => '999941057058',
            'date_of_birth' => '1996-04-18',
            'marital_status' => 'Single',
            'living_with' => 'Family',
            'position_title' => 'Assistant Manager, Bengaluru',
            'expected_salary' => 70000,
            'experience' => 'experienced',
            'notice_period_days' => 30,
            'jobs' => [['company' => 'Example Services', 'designation' => 'Team Leader', 'from' => '2021-06', 'current' => true, 'reason' => 'Better opportunity', 'salary' => 55000]],
            'references' => [['name' => 'Asha Pillai', 'relationship' => 'Reporting manager', 'company' => 'Example Services', 'mobile' => '9000200001']],
            'qualification' => 'Graduate',
            'education' => [
                '10th' => ['institute' => 'Example High School', 'marks' => '82', 'year' => 2012],
                '12th' => ['course' => 'Commerce', 'institute' => 'Example High School', 'marks' => '76.5', 'year' => 2014],
                'Graduation' => ['course' => 'B.Com', 'institute' => 'Example College', 'marks' => '7.8', 'year' => 2017],
            ],
            'family' => [
                'father' => ['name' => 'Ramesh Kumar', 'occupation' => 'Retired'],
                'mother' => ['name' => 'Sunita Kumar', 'occupation' => 'Homemaker'],
            ],
            'address' => ['present' => ['line' => '12 Residency Road', 'city' => 'Bengaluru', 'state' => 'Karnataka', 'pin' => '560025']],
            'same_address' => true,
        ], ['photo' => $this->picture('photo'), 'signature' => $this->picture('signature')], (string) Str::uuid());
    }

    private function picture(string $name): UploadedFile
    {
        $image = imagecreatetruecolor(300, $name === 'photo' ? 360 : 100);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 226, 232, 240));
        $ink = (int) imagecolorallocate($image, 15, 60, 90);

        if ($name === 'photo') {
            imagefilledellipse($image, 150, 130, 120, 140, $ink);
            imagefilledellipse($image, 150, 350, 240, 240, $ink);
        } else {
            imagesetthickness($image, 4);
            imageline($image, 30, 70, 140, 30, $ink);
            imageline($image, 140, 30, 270, 65, $ink);
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'demo-picture-');
        imagepng($image, $path);

        return new UploadedFile($path, "{$name}.png", 'image/png', test: true);
    }
}
