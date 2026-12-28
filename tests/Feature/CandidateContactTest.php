<?php

use App\Enums\ActivityOutcome;
use App\Enums\ActivityType;
use App\Filament\Pages\Profile;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Livewire\CandidateContact;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\RecruitmentDailyActivity;
use App\Models\User;
use App\Services\CandidateTimelineService;
use App\Services\RecruiterContact;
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
        ->assertSeeHtml('href="tel:9710000123"')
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
        ->assertSeeHtml('href="tel:9710000123"')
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
