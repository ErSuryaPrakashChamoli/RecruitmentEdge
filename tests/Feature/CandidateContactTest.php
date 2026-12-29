<?php

use App\Enums\ActivityOutcome;
use App\Enums\ActivityType;
use App\Enums\ContactApp;
use App\Filament\Pages\Profile;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Livewire\CandidateContact;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\RecruitmentDailyActivity;
use App\Models\RecruitmentSetting;
use App\Models\User;
use App\Services\CandidateTimelineService;
use App\Services\RecruiterContact;
use chillerlan\QRCode\QRCode;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * The phone, WhatsApp and email icons beside a candidate (owner, 2026-12-28): everyone uses their own accounts, signed
 * with their own details from My Profile, and says afterwards how it went.
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->recruiter = Employee::factory()->create(['first_name' => 'Ravi', 'last_name' => 'Kumar', 'mobile' => '9000000009', 'email' => 'private@home.test']);
    $this->user = User::factory()->create(['employee_id' => $this->recruiter->id])->assignRole('recruiter');
    $this->candidate = Candidate::factory()->create(['full_name' => 'Asha Rao', 'mobile' => '9710000123', 'email' => 'asha@example.com']);
    $this->application = CandidateApplication::factory()->create(['candidate_id' => $this->candidate->id, 'recruiter_id' => $this->recruiter->id]);
    actingAs($this->user);
});

test('people save their own contact details in My Profile, and HR\'s details stay as they are', function (): void {
    Livewire::test(Profile::class)
        ->fillForm(['contact_mobile' => '98765 43210', 'contact_whatsapp' => '9876543211', 'contact_email' => 'ravi@work.test'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->recruiter->fresh()->only(['contact_mobile', 'contact_whatsapp', 'contact_email', 'mobile', 'email']))->toBe([
        'contact_mobile' => '9876543210', 'contact_whatsapp' => '9876543211', 'contact_email' => 'ravi@work.test',
        'mobile' => '9000000009', 'email' => 'private@home.test',
    ]);

    Livewire::test(Profile::class)->assertFormSet(['contact_mobile' => '9876543210', 'contact_email' => 'ravi@work.test']);
});

test('an incomplete number is refused in My Profile', function (): void {
    Livewire::test(Profile::class)->fillForm(['contact_mobile' => '98765'])->call('save')->assertHasFormErrors(['contact_mobile']);
});

test('the ready message is signed with the details of whoever is signed in', function (): void {
    $this->recruiter->update(['contact_mobile' => '9876543210', 'contact_email' => 'ravi@work.test']);
    $colleague = Employee::factory()->create(['first_name' => 'Meena', 'last_name' => 'Shah', 'contact_mobile' => '9123456780', 'contact_whatsapp' => '9123456781']);
    $contact = app(RecruiterContact::class);

    $mine = $contact->message($this->user->fresh(), $this->candidate, $this->application);
    $theirs = $contact->message(User::factory()->create(['employee_id' => $colleague->id]), $this->candidate, $this->application);

    expect($mine)->toContain('Hello Asha Rao', 'This is Ravi Kumar', $this->application->requisition->designation->name, 'Phone: +919876543210', 'Email: ravi@work.test')
        ->not->toContain('WhatsApp:')
        ->and($theirs)->toContain('This is Meena Shah', 'Phone: +919123456780', 'WhatsApp: +919123456781')
        ->not->toContain('9876543210');
});

test('the number and email HR keeps are never put in a message to a candidate', function (): void {
    expect(app(RecruiterContact::class)->message($this->user, $this->candidate, $this->application))
        ->not->toContain('9000000009')
        ->not->toContain('private@home.test');
});

test('the email link carries the subject and message, and an address cannot add fields to it', function (): void {
    $this->candidate->email = 'asha@example.com?bcc=other@example.com';

    $url = app(RecruiterContact::class)->url(ActivityType::Email, $this->user, $this->candidate, $this->application);

    expect($url)->toStartWith('mailto:asha@example.com%3Fbcc%3Dother@example.com?subject=')->toContain('&body=Hello%20Asha%20Rao%2C%0D%0A');
});

test('a call is saved with its outcome, for the person who made it, and shows in the timeline', function (): void {
    Livewire::test(CandidateContact::class, ['candidateId' => $this->candidate->id, 'applicationId' => $this->application->id])
        ->assertDontSeeHtml('href="tel:9710000123"')
        ->assertSeeHtml('mountAction')
        ->callAction('contactMade', data: ['outcome' => ActivityOutcome::Connected->value, 'remarks' => 'Will send the resume'], arguments: ['channel' => 'call'])
        ->assertDispatched('refresh-page');

    $activity = RecruitmentDailyActivity::query()->sole();

    expect($activity->activity_type)->toBe(ActivityType::Call)
        ->and($activity->outcome)->toBe(ActivityOutcome::Connected)
        ->and($activity->recruiter_id)->toBe($this->recruiter->id)
        ->and($activity->candidate_application_id)->toBe($this->application->id)
        ->and(app(CandidateTimelineService::class)->forApplication($this->application->fresh())->pluck('title'))->toContain('Call — Connected');
});

test('a call needs its outcome; a message does not', function (): void {
    $contact = Livewire::test(CandidateContact::class, ['candidateId' => $this->candidate->id, 'applicationId' => $this->application->id]);

    $contact->callAction('contactMade', arguments: ['channel' => 'call'])->assertHasFormErrors(['outcome']);
    expect(RecruitmentDailyActivity::query()->count())->toBe(0);

    Livewire::test(CandidateContact::class, ['candidateId' => $this->candidate->id, 'applicationId' => $this->application->id])
        ->callAction('contactMade', arguments: ['channel' => 'whatsapp']);
    expect(RecruitmentDailyActivity::query()->sole()->activity_type)->toBe(ActivityType::WhatsApp);
});

test('a contact with somebody who has not applied yet shows in their timeline', function (): void {
    $candidate = Candidate::factory()->create(['created_by' => $this->recruiter->id, 'mobile' => '9710000124']);

    Livewire::test(CandidateContact::class, ['candidateId' => $candidate->id, 'chips' => true])
        ->callAction('contactMade', arguments: ['channel' => 'email']);

    expect(app(CandidateTimelineService::class)->forCandidate($candidate)->pluck('title'))->toContain('Email');
});

test('with two applications the contact is saved on the one chosen', function (): void {
    $second = CandidateApplication::factory()->create(['candidate_id' => $this->candidate->id, 'recruiter_id' => $this->recruiter->id]);

    Livewire::test(CandidateContact::class, ['candidateId' => $this->candidate->id, 'chips' => true])
        ->callAction('contactMade', data: ['candidate_application_id' => $this->application->id], arguments: ['channel' => 'email']);

    expect(RecruitmentDailyActivity::query()->sole()->candidate_application_id)->toBe($this->application->id)->not->toBe($second->id);
});

test('without the permission to log activities the icons only open the apps', function (): void {
    $this->user->roles->first()->revokePermissionTo('activities.log');
    actingAs($this->user->fresh());

    Livewire::test(CandidateContact::class, ['candidateId' => $this->candidate->id, 'applicationId' => $this->application->id])
        ->assertSeeHtml("mountAction('scanToCall')")
        ->assertDontSeeHtml("mountAction('contactMade'")
        ->assertActionHidden('contactMade', ['channel' => 'call']);
});

test('a candidate outside the person\'s team is not shown', function (): void {
    $other = CandidateApplication::factory()->create(['candidate_id' => Candidate::factory()->create(['mobile' => '9710000999'])->id]);

    Livewire::test(CandidateContact::class, ['candidateId' => $other->candidate_id, 'applicationId' => $other->id])
        ->assertDontSee('9710000999')
        ->assertActionHidden('contactMade', ['channel' => 'call']);
});

test('the candidate page shows the number and address as links', function (): void {
    $this->get(CandidateResource::getUrl('view', ['record' => $this->candidate]))
        ->assertOk()
        ->assertSee('9710000123')
        ->assertSee('mailto:asha@example.com?subject=', false);
});

test('everyone chooses their own apps beside a candidate, and can change them again', function (): void {
    $contact = Livewire::test(CandidateContact::class, ['candidateId' => $this->candidate->id, 'chips' => true])
        ->callAction('contactSettings', data: ['contact_call_app' => 'computer_calling', 'contact_whatsapp_app' => 'whatsapp_web', 'contact_email_app' => 'gmail', 'contact_email' => 'ravi@work.test'])
        ->assertHasNoErrors()
        ->assertSeeHtml('href="tel:9710000123"')
        ->assertSeeHtml('https://web.whatsapp.com/send?phone=919710000123')
        ->assertSeeHtml('https://mail.google.com/mail/?authuser=ravi%40work.test');

    $contact->callAction('contactSettings', data: ['contact_call_app' => 'mobile_scan', 'contact_whatsapp_app' => 'whatsapp_desktop'])
        ->assertDontSeeHtml('href="tel:9710000123"')
        ->assertSeeHtml('whatsapp://send?phone=919710000123');

    $colleague = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->employee;
    expect(app(RecruiterContact::class)->app($colleague, ActivityType::WhatsApp))->toBe(ContactApp::WhatsAppAsk);
});

test('My Profile has the same choices', function (): void {
    Livewire::test(Profile::class)
        ->assertFormSet(['contact_call_app' => 'mobile_scan'])
        ->fillForm(['contact_call_app' => 'computer_calling'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->recruiter->fresh()->contact_call_app)->toBe(ContactApp::ComputerCalling)
        ->and($this->recruiter->fresh()->contact_email_app)->toBeNull();
});

test('an app of another channel is refused', function (): void {
    Livewire::test(CandidateContact::class, ['candidateId' => $this->candidate->id])
        ->callAction('contactSettings', data: ['contact_call_app' => 'gmail'])
        ->assertHasFormErrors(['contact_call_app']);
});

test('the code on the screen dials the candidate, with the country code', function (): void {
    $svg = base64_decode(explode(',', app(RecruiterContact::class)->callCode($this->candidate), 2)[1]);
    $expected = (new QRCode)->addByteSegment('tel:+919710000123')->getQRMatrix();

    expect($svg)->toContain('<svg')->toContain("0 0 {$expected->getSize()} {$expected->getSize()}");

    Livewire::test(CandidateContact::class, ['candidateId' => $this->candidate->id])
        ->mountAction('contactMade', ['channel' => 'call'])
        ->assertMountedActionModalSeeHtml(['data:image/svg+xml;base64,', 'Call from this computer instead']);
});

test('on a mobile the phone dials at once', function (): void {
    Livewire::withHeaders(['User-Agent' => 'Mozilla/5.0 (Linux; Android 15) Mobile Safari/537.36'])
        ->test(CandidateContact::class, ['candidateId' => $this->candidate->id])
        ->assertSeeHtml('href="tel:9710000123"');
});

test('the email icon opens the webmail set in the configuration, and follows it when it changes', function (): void {
    $this->recruiter->update(['contact_email' => 'ravi@work.test']);
    $contact = app(RecruiterContact::class);
    $url = fn (): string => $contact->url(ActivityType::Email, $this->user->fresh(), $this->candidate, $this->application);

    expect($url())->toStartWith('mailto:');

    RecruitmentSetting::put('company_webmail_link', 'https://mail.work.test/?view=compose&to={to}&subject={subject}&body={body}');
    $this->candidate->full_name = 'Asha & Rao';
    expect($url())->toStartWith('https://mail.work.test/?view=compose&to=asha%40example.com&subject=')
        ->toContain('&body=Hello%20Asha%20and%20Rao');

    RecruitmentSetting::put('company_webmail_link', 'https://other.test/new?to={to}');
    expect($url())->toBe('https://other.test/new?to=asha%40example.com');

    $this->recruiter->update(['contact_email_app' => ContactApp::CompanyWebmail]);
    RecruitmentSetting::put('company_webmail_link', '');
    expect($url())->toStartWith('mailto:');
});

test('only a web address with a place for the candidate is taken as the webmail', function (string $link, bool $taken): void {
    expect(RecruiterContact::isWebmailLink($link))->toBe($taken);
})->with([
    ['https://mail.work.test/?view=compose&to={to}', true],
    ['https://mail.work.test/', false],
    ['javascript:alert(1)//{to}', false],
    ['https://{to}/', false],
]);

test('the ready messages use the company\'s own wording, one for WhatsApp and one for email', function (): void {
    RecruitmentSetting::put('contact_whatsapp_message', "Namaste {candidate}, {recruiter} here about {position}.\r\nCall me: {mobile}\r\nThank you");
    $contact = app(RecruiterContact::class);
    $position = $this->application->requisition->designation->name;

    expect($contact->message($this->user, $this->candidate, $this->application))->toBe("Namaste Asha Rao, Ravi Kumar here about {$position}.\nThank you")
        ->and($contact->url(ActivityType::WhatsApp, $this->user, $this->candidate, $this->application))->toContain('text=Namaste%20Asha%20Rao')
        ->and($contact->url(ActivityType::Email, $this->user, $this->candidate, $this->application))->toContain('body=Hello%20Asha%20Rao');

    $this->recruiter->update(['contact_mobile' => '9876543210']);
    expect($contact->message($this->user->fresh(), $this->candidate, $this->application))->toContain('Call me: +919876543210');

    RecruitmentSetting::put('contact_whatsapp_message', '');
    expect($contact->message($this->user, $this->candidate))->toContain('Hello Asha Rao', 'about the open position');
});

test('every recruiter writes their own message, and the others keep the company\'s', function (): void {
    $contact = app(RecruiterContact::class);
    $colleague = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    $icons = fn () => Livewire::test(CandidateContact::class, ['candidateId' => $this->candidate->id]);

    $icons()->callAction('contactSettings', data: ['contact_whatsapp_message' => 'Hi {candidate}, Ravi here!'])
        ->assertHasNoErrors()
        ->assertSeeHtml('text=Hi%20Asha%20Rao%2C%20Ravi%20here%21');

    expect($contact->message($colleague, $this->candidate))->toStartWith('Hello Asha Rao')
        ->and($this->recruiter->fresh()->contact_email_message)->toBeNull();

    $icons()->callAction('contactSettings', data: ['contact_whatsapp_message' => 'Hi {name}'])->assertHasFormErrors(['contact_whatsapp_message']);

    $icons()->callAction('contactSettings', data: ['contact_whatsapp_message' => ''])->assertHasNoErrors();
    expect($contact->message($this->user->fresh(), $this->candidate))->toStartWith('Hello Asha Rao');
});

test('saving the contact settings untouched keeps following the company\'s message', function (): void {
    Livewire::test(Profile::class)->call('save')->assertHasNoFormErrors();
    RecruitmentSetting::put('contact_whatsapp_message', 'New wording for {candidate}');

    expect($this->recruiter->fresh()->contact_whatsapp_message)->toBeNull()
        ->and(app(RecruiterContact::class)->message($this->user->fresh(), $this->candidate))->toBe('New wording for Asha Rao');
});
