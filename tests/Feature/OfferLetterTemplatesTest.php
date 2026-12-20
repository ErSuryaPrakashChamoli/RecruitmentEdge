<?php

use App\Enums\CandidateStage;
use App\Enums\OfferStatus;
use App\Filament\Resources\OfferLetterTemplates\OfferLetterTemplateResource;
use App\Filament\Resources\OfferLetterTemplates\Pages\CreateOfferLetterTemplate;
use App\Filament\Resources\Offers\Pages\EditOffer;
use App\Filament\Resources\Offers\Pages\ListOffers;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Models\Role;
use App\Models\User;
use App\Services\OfferLetterRenderer;
use App\Services\OfferService;
use Database\Seeders\RecruitmentReferenceDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    Storage::fake('local');
    $this->seed(RolePermissionSeeder::class);

    $this->recruiter = Employee::factory()->create();
    $this->application = CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->id]);
    $this->application->candidate->update(['full_name' => 'Asha Verma']);
    $this->offer = Offer::factory()->create([
        'candidate_application_id' => $this->application->id,
        'status' => OfferStatus::Initiated,
        'offered_ctc' => 1200000,
    ]);
});

function actingAsLetterUser(Employee $employee, string $role): User
{
    $user = User::factory()->create(['employee_id' => $employee->id]);
    $user->assignRole($role);
    actingAs($user);

    return $user;
}

test('merge tags in the letter are filled from the offer', function (): void {
    OfferLetterTemplate::factory()->default()->create();

    $html = app(OfferLetterRenderer::class)->renderBody($this->offer);

    expect(strip_tags($html))->toBe('Dear Asha Verma, your offered CTC is ₹12,00,000.00.')
        ->and($html)->not->toContain('"></span>');
});

test('the letter body comes from the offer, then its template, then the default, then the built-in letter', function (): void {
    $renderer = app(OfferLetterRenderer::class);

    expect($renderer->bodyFor($this->offer))->toBeNull()
        ->and($renderer->sourceFor($this->offer))->toBe('built_in');

    $default = OfferLetterTemplate::factory()->default()->create(['body' => '<p>Default wording</p>']);
    expect($renderer->bodyFor($this->offer->fresh()))->toBe($default->body)
        ->and($renderer->sourceFor($this->offer->fresh()))->toBe('rich_text');

    $chosen = OfferLetterTemplate::factory()->create(['body' => '<p>Chosen wording</p>']);
    $this->offer->update(['offer_letter_template_id' => $chosen->id]);
    expect($renderer->bodyFor($this->offer->fresh()))->toBe($chosen->body);

    $chosen->update(['is_active' => false]);
    expect($renderer->bodyFor($this->offer->fresh()))->toBe($default->body);

    $this->offer->update(['offer_letter_body' => '<p>Tailored wording</p>']);
    expect($renderer->bodyFor($this->offer->fresh()))->toBe('<p>Tailored wording</p>')
        ->and($renderer->sourceFor($this->offer->fresh()))->toBe('custom');
});

test('saving a template as default clears the previous default', function (): void {
    $first = OfferLetterTemplate::factory()->default()->create();
    $second = OfferLetterTemplate::factory()->default()->create();

    expect($first->fresh()->is_default)->toBeFalse()
        ->and(OfferLetterTemplate::defaultTemplate()?->is($second))->toBeTrue();
});

test('offer letter templates are managed by the CHRO, VP HR and whoever is given the permission', function (): void {
    $manager = actingAsLetterUser($this->recruiter, 'manager');
    $this->get(OfferLetterTemplateResource::getUrl('index'))->assertForbidden();
    $this->get(OfferLetterTemplateResource::getUrl('create'))->assertForbidden();

    Role::byKeyOrFail('manager')->givePermissionTo('offer-letters.manage');
    actingAs($manager->fresh());
    $this->get(OfferLetterTemplateResource::getUrl('create'))->assertSuccessful();

    actingAsLetterUser(Employee::factory()->create(), 'chro');
    $this->get(OfferLetterTemplateResource::getUrl('index'))->assertSuccessful();

    actingAsLetterUser(Employee::factory()->create(), 'vp_hr');
    $this->get(OfferLetterTemplateResource::getUrl('index'))->assertSuccessful();

    Livewire::test(CreateOfferLetterTemplate::class)
        ->fillForm([
            'name' => 'Sales Offer Letter',
            'body' => '<p>Welcome <span data-type="mergeTag" data-id="candidate_name"></span></p>',
            'is_default' => true,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(OfferLetterTemplate::defaultTemplate()?->name)->toBe('Sales Offer Letter');
});

test('who manages the offer letters can tailor one offer\'s letter and reset it to the template', function (): void {
    $template = OfferLetterTemplate::factory()->default()->create();
    actingAsLetterUser($this->recruiter, 'vp_hr');

    Livewire::test(EditOffer::class, ['record' => $this->offer->getKey()])
        ->callAction('customizeOfferLetter', data: [
            'offer_letter_template_id' => $template->id,
            'offer_letter_body' => '<p>Special joining terms for <span data-type="mergeTag" data-id="candidate_name"></span></p>',
        ])
        ->assertHasNoFormErrors()
        ->assertNotified('Offer letter saved');

    expect($this->offer->fresh()->offer_letter_body)->toContain('Special joining terms')
        ->and(strip_tags(app(OfferLetterRenderer::class)->renderBody($this->offer->fresh())))->toBe('Special joining terms for Asha Verma');

    Livewire::test(EditOffer::class, ['record' => $this->offer->getKey()])
        ->callAction('resetOfferLetter')
        ->assertNotified('Offer letter reset to template');

    expect($this->offer->fresh()->offer_letter_body)->toBeNull();
});

test('everyone else chooses a letter for the offer but cannot write its wording', function (string $role): void {
    $letter = OfferLetterTemplate::factory()->create(['name' => 'Sales letter']);
    $retired = OfferLetterTemplate::factory()->create(['is_active' => false]);
    $user = actingAsLetterUser($this->recruiter, $role);

    Livewire::test(ListOffers::class)
        ->assertActionHidden(TestAction::make('customizeOfferLetter')->table($this->offer))
        ->callAction(TestAction::make('chooseOfferLetter')->table($this->offer), data: ['offer_letter_template_id' => $retired->id])
        ->assertHasFormErrors(['offer_letter_template_id']);

    Livewire::test(ListOffers::class)
        ->callAction(TestAction::make('chooseOfferLetter')->table($this->offer), data: ['offer_letter_template_id' => $letter->id])
        ->assertHasNoFormErrors()
        ->assertNotified('Offer letter saved');

    expect($this->offer->fresh())->offer_letter_template_id->toBe($letter->id)->offer_letter_body->toBeNull()
        ->and(fn () => app(OfferService::class)->updateTerms($this->offer->fresh(), ['offer_letter_body' => '<p>Mine</p>'], $user))->toThrow(DomainException::class, 'Only someone who manages the offer letters')
        ->and($this->offer->fresh()->offer_letter_body)->toBeNull();
})->with(['recruiter', 'manager']);

test('everyone else cannot discard or replace wording written for the offer, nor slip it into a new offer or a revision', function (string $role): void {
    $this->offer->update(['offer_letter_body' => '<p>Agreed wording</p>']);
    $user = actingAsLetterUser($this->recruiter, $role);
    $offers = app(OfferService::class);

    Livewire::test(EditOffer::class, ['record' => $this->offer->getKey()])
        ->assertActionHidden('customizeOfferLetter')
        ->assertActionHidden('resetOfferLetter')
        ->assertFormFieldIsDisabled('offer_letter_template_id')
        ->assertSee('Only someone who manages the offer letters can change it');

    Livewire::test(ListOffers::class)
        ->assertActionHidden(TestAction::make('chooseOfferLetter')->table($this->offer));

    expect(fn () => $offers->updateTerms($this->offer->fresh(), ['offer_letter_body' => null], $user))->toThrow(DomainException::class, 'Only someone who manages the offer letters');

    $selected = CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->id, 'current_stage' => CandidateStage::Selected]);
    expect(fn () => $offers->create(['offer_code' => 'OFR-LETTER-1', 'candidate_application_id' => $selected->id, 'offer_date' => now(), 'offer_letter_body' => '<p>Mine</p>'], $this->recruiter))->toThrow(DomainException::class, 'Only someone who manages the offer letters');

    lifecycleFixture(fn () => $this->offer->update(['status' => OfferStatus::Released]));
    expect(fn () => $offers->requestRevision($this->offer->fresh(), ['offer_letter_body' => '<p>Mine</p>'], 'New wording', $user))->toThrow(DomainException::class, 'Only someone who manages the offer letters')
        ->and($this->offer->fresh()->offer_letter_body)->toBe('<p>Agreed wording</p>');
})->with(['recruiter', 'manager']);

test('the letter cannot be customised once the candidate has decided on the offer', function (): void {
    lifecycleFixture(fn () => $this->offer->update(['status' => OfferStatus::Accepted]));
    actingAsLetterUser($this->recruiter, 'vp_hr');

    Livewire::test(EditOffer::class, ['record' => $this->offer->getKey()])
        ->assertActionHidden('customizeOfferLetter');
});

test('downloading an offer letter renders the template-based PDF', function (): void {
    OfferLetterTemplate::factory()->default()->create();
    actingAsLetterUser($this->recruiter, 'manager');

    Livewire::test(EditOffer::class, ['record' => $this->offer->getKey()])
        ->callAction('downloadOfferLetter')
        ->assertFileDownloaded("offer-letter-{$this->offer->offer_code}.pdf");
});

test('the reference data seeder adds one default template and never replaces an admin default', function (): void {
    $this->seed(RecruitmentReferenceDataSeeder::class);
    $this->seed(RecruitmentReferenceDataSeeder::class);

    expect(OfferLetterTemplate::query()->count())->toBe(1)
        ->and(OfferLetterTemplate::defaultTemplate()?->name)->toBe('Standard Offer Letter');

    OfferLetterTemplate::query()->delete();
    OfferLetterTemplate::factory()->default()->create(['name' => 'Our Letter']);
    $this->seed(RecruitmentReferenceDataSeeder::class);

    expect(OfferLetterTemplate::defaultTemplate()?->name)->toBe('Our Letter')
        ->and(OfferLetterTemplate::systemTemplate()?->is_default)->toBeFalse();
});
