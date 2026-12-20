<?php

use App\Enums\CommunicationChannel;
use App\Enums\JobPostingStatus;
use App\Enums\RequisitionStatus;
use App\Enums\TemplateLibraryCategory;
use App\Enums\TemplateStatus;
use App\Filament\Pages\TemplateLibrary;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateSource;
use App\Models\CommunicationTemplate;
use App\Models\Employee;
use App\Models\Interviewer;
use App\Models\JobPosting;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Models\RecruitmentPipelineTemplate;
use App\Models\RecruitmentPipelineTemplateStage;
use App\Models\RecruitmentRejectionReason;
use App\Models\RecruitmentRequisition;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Automation\Actions\Handlers\SendCommunicationAction;
use App\Services\Communication\MessageContext;
use App\Services\Communication\TemplateRenderer;
use App\Services\InterviewerImportService;
use App\Services\OfferLetterRenderer;
use App\Services\TemplateLibrary\TemplateLibraryCatalog;
use App\Services\TemplateLibrary\TemplateLibraryService;
use App\Services\Tenancy\TenantContext;
use Database\Seeders\RecruitmentReferenceDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->library = app(TemplateLibraryService::class);
});

function templateLibraryUser(string $role): User
{
    $user = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole($role);
    actingAs($user);

    return $user;
}

/**
 * @return array<string, int>
 */
function templateLibraryRecordCounts(): array
{
    return [
        'messages' => CommunicationTemplate::query()->count(),
        'letters' => OfferLetterTemplate::query()->count(),
        'pipelines' => RecruitmentPipelineTemplate::query()->count(),
        'sources' => CandidateSource::withTrashed()->count(),
        'reasons' => RecruitmentRejectionReason::withTrashed()->count(),
    ];
}

test('each role sees the kinds of template it may create', function (string $role, array $categories): void {
    templateLibraryUser($role);

    expect(TemplateLibrary::visibleCategories()->map->value->all())->toBe($categories);
    get(TemplateLibrary::getUrl())->assertOk();
})->with([
    'chro' => ['chro', array_column(TemplateLibraryCategory::cases(), 'value')],
    'vp_hr' => ['vp_hr', ['job_descriptions', 'pipelines', 'messages', 'offer_letters', 'automation']],
    'manager' => ['manager', ['job_descriptions', 'automation']],
]);

test('people who manage no templates cannot open the library', function (string $role): void {
    templateLibraryUser($role);

    get(TemplateLibrary::getUrl())->assertForbidden();
})->with(['assistant_manager', 'recruiter', 'employee']);

test('every template of every kind is listed and can be previewed', function (TemplateLibraryCategory $category): void {
    templateLibraryUser('chro');
    $page = Livewire::test(TemplateLibrary::class)->call('showCategory', $category->value);

    foreach (app(TemplateLibraryCatalog::class)->templates($category) as $key => $template) {
        $page->assertSee($template['name'])
            ->mountAction('preview', arguments: ['category' => $category->value, 'key' => $key])
            ->assertMountedActionModalSee([$template['name'], $template['use_when'], 'Find it later'])
            ->unmountAction();
    }
})->with(TemplateLibraryCategory::cases());

test('previews name the values that are filled in later', function (): void {
    expect($this->library->preview(TemplateLibraryCategory::Messages, 'interview_scheduled')['messages'][0]['body'])->toContain('Dear [Candidate first name]', 'Date: [Interview date]')
        ->and(strip_tags($this->library->preview(TemplateLibraryCategory::OfferLetters, 'full_time')['html']))->toContain('Dear [Candidate name]', '[Offered CTC] per annum');
});

test('adding a message from the page saves a versioned draft per channel, with the source in the audit trail', function (): void {
    $user = templateLibraryUser('vp_hr');

    Livewire::test(TemplateLibrary::class)
        ->callAction('addTemplate', arguments: ['category' => 'messages', 'key' => 'application_shortlisted'])
        ->assertNotified('Added to your workspace');

    $messages = CommunicationTemplate::query()->where('key', 'application_shortlisted')->get()->keyBy(fn (CommunicationTemplate $message): string => $message->channel->value);

    expect($messages->keys()->sort()->values()->all())->toBe(['email', 'sms', 'whatsapp'])
        ->and($messages->every(fn (CommunicationTemplate $message): bool => $message->status === TemplateStatus::Draft && $message->versions()->count() === 1))->toBeTrue()
        ->and($messages['email']->subject)->toBe('You are shortlisted for {{requisition.title}}')
        ->and($messages['sms']->subject)->toBeNull()
        ->and($messages['email']->created_by)->toBe($user->employee_id)
        ->and(AuditLog::query()->where('auditable_type', $messages['email']->getMorphClass())->where('auditable_id', $messages['email']->id)->where('action', 'created')->value('reason'))->toBe('Added from the Template Library');
});

test('a template can be added from its preview, and the button is gone once it is there', function (): void {
    templateLibraryUser('chro');
    $arguments = ['category' => 'pipelines', 'key' => 'campus-hiring'];

    Livewire::test(TemplateLibrary::class)
        ->mountAction('preview', arguments: $arguments)
        ->assertMountedActionModalSee('Add to workspace')
        ->assertMountedActionModalDontSee('You already have this')
        ->callMountedAction()
        ->assertNotified('Added to your workspace')
        ->mountAction('preview', arguments: $arguments)
        ->assertMountedActionModalDontSee('Add to workspace')
        ->assertMountedActionModalSee('You already have this');

    $pipeline = RecruitmentPipelineTemplate::query()->where('slug', 'campus-hiring')->sole();

    expect($pipeline->templateStages()->with('stage')->get()->pluck('stage.code')->all())
        ->toBe(['sourced', 'interested', 'aptitude_test', 'shortlisted', 'group_discussion', 'final_interview', 'selected', 'offer_released', 'offer_accepted', 'joined'])
        ->and($pipeline->is_default)->toBeFalse();
});

test('an added offer letter is filled in from the offer', function (): void {
    $this->library->add(templateLibraryUser('chro'), TemplateLibraryCategory::OfferLetters, 'full_time');
    $letter = OfferLetterTemplate::query()->sole();
    $application = CandidateApplication::factory()->create();
    $application->candidate->update(['full_name' => 'Asha Verma']);
    $offer = Offer::factory()->create(['candidate_application_id' => $application->id, 'offer_letter_template_id' => $letter->id, 'offered_ctc' => 1200000]);

    expect($letter->is_active)->toBeTrue()
        ->and($letter->is_default)->toBeFalse()
        ->and(strip_tags(app(OfferLetterRenderer::class)->renderBody($offer)))->toContain('Dear Asha Verma,', '₹12,00,000.00 per annum')->not->toContain('{');
});

test('"Add all" adds every template of a kind once', function (TemplateLibraryCategory $category): void {
    templateLibraryUser('chro');
    $before = templateLibraryRecordCounts();

    Livewire::test(TemplateLibrary::class)->callAction('addAll', arguments: ['category' => $category->value])->assertNotified('Added to your workspace');
    $after = templateLibraryRecordCounts();

    expect(array_sum($after) - array_sum($before))->toBe($this->library->overview($category)->sum('total'))
        ->and($this->library->overview($category)->sum('missing'))->toBe(0);

    Livewire::test(TemplateLibrary::class)->callAction('addAll', arguments: ['category' => $category->value])->assertNotified('Already in your workspace');

    expect(templateLibraryRecordCounts())->toBe($after);
})->with(array_values(array_filter(TemplateLibraryCategory::cases(), fn (TemplateLibraryCategory $category): bool => $category->isInstallable())));

test('library pipelines never set a stage as one that can be left out', function (): void {
    $this->library->addAll(templateLibraryUser('chro'), TemplateLibraryCategory::Pipelines);

    expect(RecruitmentPipelineTemplateStage::query()->count())->toBeGreaterThan(0)
        ->and(RecruitmentPipelineTemplateStage::query()->whereNotNull('is_skippable')->count())->toBe(0);
});

test('what the organisation customised, renamed or archived is left alone', function (): void {
    $user = templateLibraryUser('chro');
    $message = CommunicationTemplate::factory()->create(['key' => 'application_received', 'channel' => CommunicationChannel::Email, 'language' => 'en', 'body' => 'Our own wording', 'status' => TemplateStatus::Active]);
    $source = CandidateSource::factory()->create(['name' => 'naukri', 'code' => 'PORTAL-1']);
    $source->delete();
    $this->library->add($user, TemplateLibraryCategory::OfferLetters, 'internship');
    OfferLetterTemplate::query()->sole()->update(['name' => 'Trainee letter', 'body' => '<p>Our trainee terms</p>']);

    $added = [
        $this->library->add($user, TemplateLibraryCategory::Messages, 'application_received'),
        $this->library->add($user, TemplateLibraryCategory::CandidateSources, 'job_portals'),
        $this->library->add($user, TemplateLibraryCategory::OfferLetters, 'internship'),
    ];

    expect($added)->toBe([2, 5, 0])
        ->and($message->fresh()->only(['body', 'status', 'version']))->toBe(['body' => 'Our own wording', 'status' => TemplateStatus::Active, 'version' => 1])
        ->and(CandidateSource::withTrashed()->where('name', 'like', 'naukri')->count())->toBe(1)
        ->and($source->fresh()->trashed())->toBeTrue()
        ->and(OfferLetterTemplate::query()->pluck('name')->all())->toBe(['Trainee letter']);
});

test('the starter data of a new organisation is recognised, not added again under another name', function (): void {
    $this->seed(RecruitmentReferenceDataSeeder::class);
    $user = templateLibraryUser('chro');

    expect($this->library->overview(TemplateLibraryCategory::Pipelines)->where('missing', 0)->keys()->all())->toBe(['high-volume-hiring', 'campus-hiring', 'technology-hiring', 'leadership-hiring']);

    $this->library->addAll($user, TemplateLibraryCategory::CandidateSources);
    $this->library->addAll($user, TemplateLibraryCategory::RejectionReasons);

    expect(CandidateSource::query()->whereIn('name', ['Career Site', 'Consultant / Agency'])->exists())->toBeFalse()
        ->and(CandidateSource::query()->where('name', 'Foundit')->count())->toBe(1)
        ->and(RecruitmentRejectionReason::query()->whereIn('name', ['Salary Expectation Too High', 'Notice Period Too Long'])->exists())->toBeFalse()
        ->and(RecruitmentRejectionReason::query()->where('name', 'Did Not Join')->count())->toBe(1);
});

test('a kind of template the role may not create is refused, whatever the browser sends', function (): void {
    $user = templateLibraryUser('manager');

    foreach (['addTemplate', 'addAll', 'preview'] as $action) {
        Livewire::test(TemplateLibrary::class)->call('mountAction', $action, ['category' => 'offer_letters', 'key' => 'full_time'])->assertForbidden();
    }

    expect(fn () => $this->library->add($user, TemplateLibraryCategory::OfferLetters, 'full_time'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->library->addAll($user, TemplateLibraryCategory::RejectionReasons))->toThrow(AuthorizationException::class)
        ->and(OfferLetterTemplate::query()->count())->toBe(0)
        ->and(RecruitmentRejectionReason::query()->count())->toBe(0);
});

test('templates are added to the current organisation only, whatever another one has', function (): void {
    $other = Tenant::factory()->create(['slug' => 'beta']);
    $user = templateLibraryUser('chro');
    TenantContext::current()->run($other, fn () => CandidateSource::factory()->create(['name' => 'Naukri', 'code' => 'SRC-NAUKRI']));

    expect($this->library->add($user, TemplateLibraryCategory::CandidateSources, 'job_portals'))->toBe(6)
        ->and(CandidateSource::query()->count())->toBe(6)
        ->and(TenantContext::current()->run($other, fn (): int => CandidateSource::query()->count()))->toBe(1);
});

test('a job description starts a draft advert for an open position', function (): void {
    $user = templateLibraryUser('chro');
    $position = RecruitmentRequisition::factory()->create(['status' => RequisitionStatus::Open]);

    Livewire::test(TemplateLibrary::class)
        ->callAction('useJobDescription', ['requisition_id' => $position->id], ['category' => 'job_descriptions', 'key' => 'sales_executive'])
        ->assertHasNoActionErrors()
        ->assertNotified('Draft advert created');

    $posting = JobPosting::query()->sole();

    expect($posting->requisition_id)->toBe($position->id)
        ->and($posting->status)->toBe(JobPostingStatus::Draft)
        ->and($posting->title)->toBe($position->designation->name)
        ->and($posting->description)->toContain('What you will do', '• Follow up on time and close orders')
        ->and(fn () => $this->library->draftPosting($user, 'software_engineer', $position->fresh()))->toThrow(DomainException::class, 'already has an advert')
        ->and($posting->fresh()->description)->toBe($posting->description);
});

test('a job description is refused for a position that is not open or not in the person\'s team', function (): void {
    $manager = templateLibraryUser('manager');
    $own = RecruitmentRequisition::factory()->create(['status' => RequisitionStatus::Draft, 'manager_id' => $manager->employee_id]);
    $foreign = RecruitmentRequisition::factory()->create(['status' => RequisitionStatus::Open]);

    expect(fn () => $this->library->draftPosting($manager, 'sales_executive', $own))->toThrow(DomainException::class, 'Open position')
        ->and(fn () => $this->library->draftPosting($manager, 'sales_executive', $foreign))->toThrow(AuthorizationException::class)
        ->and(JobPosting::query()->count())->toBe(0);
});

test('the blank interviewer file has the headings the import reads', function (): void {
    templateLibraryUser('chro');
    $employee = Employee::factory()->create(['employee_code' => 'EMP-777']);

    $download = Livewire::test(TemplateLibrary::class)
        ->callAction('downloadImportFile', arguments: ['category' => 'import_files', 'key' => 'interviewers'])
        ->assertFileDownloaded('interviewers-template.csv', "\"Emp ID\",Name,Designation\n");

    $path = tempnam(sys_get_temp_dir(), 'library').'.csv';
    file_put_contents($path, base64_decode($download->effects['download']['content'])."EMP-777,Asha Verma,Manager\n");

    expect(app(InterviewerImportService::class)->import($path)['added'])->toBe(1)
        ->and(Interviewer::query()->sole()->employee_id)->toBe($employee->id);

    unlink($path);
});

test('the library marks as automatic exactly the messages the application sends by itself', function (): void {
    $automatic = app(TemplateLibraryCatalog::class)->templates(TemplateLibraryCategory::Messages)->where('automatic', true);

    expect($automatic->keys()->sort()->values()->all())->toBe(collect(SendCommunicationAction::reservedTemplateKeys())->sort()->values()->all());
});

test('messages sent when there is no interview or no application can still be filled in', function (string $key, Closure $context): void {
    $message = app(TemplateLibraryCatalog::class)->templates(TemplateLibraryCategory::Messages)->get($key);
    $context = $context();

    foreach (['subject', 'body', 'short'] as $text) {
        expect(app(TemplateRenderer::class)->render($message[$text], $context))->not->toContain('{{');
    }
})->with([
    'talent pool, candidate only' => ['talent_pool_reengagement', fn () => new MessageContext(Candidate::factory()->create())],
    'after a missed interview' => ['interview_no_show_followup', function () {
        $application = CandidateApplication::factory()->create();

        return new MessageContext($application->candidate, $application);
    }],
]);
