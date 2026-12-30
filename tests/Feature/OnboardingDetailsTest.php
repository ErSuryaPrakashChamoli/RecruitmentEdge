<?php

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\CandidateJoinings\Pages\OnboardingDetails;
use App\Filament\Resources\CandidateJoinings\Pages\ViewCandidateJoining;
use App\Mail\CandidatePreboardingLink;
use App\Models\AuditLog;
use App\Models\CandidateDocument;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateJoining;
use App\Models\CandidateOnboardingDetail;
use App\Models\CandidatePortalAccount;
use App\Models\Employee;
use App\Models\HumiqCatalogue;
use App\Models\HumiqHandover;
use App\Models\Shift;
use App\Models\User;
use App\Services\CandidateOnboardingService;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\OfferService;
use App\Services\OnboardingSections;
use Database\Factories\CandidateInformationSheetFactory;
use Database\Factories\CandidateOnboardingDetailFactory;
use Database\Factories\HumiqCatalogueFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Api\HumiqWorld;

/*
 * Preboarding (HumIQ hand-over contract 1.3): the candidate fills in what HR needs through the emailed link, the
 * recruiter settles the employment details, and RMS hands nobody over to HumIQ until all of it is there.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-14T09:00:00Z'));
    $this->humiq = HumiqWorld::build($this->tenant);
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
});

/**
 * The fixture candidate signed in to the portal, asked for their details and with nothing filled in yet.
 */
function onboardingCandidate(CandidateJoining $joining): CandidatePortalAccount
{
    $candidate = $joining->candidateApplication->candidate;
    CandidateOnboardingDetail::query()->where('candidate_id', $candidate->id)->sole()
        ->fill(['details_encrypted' => null, 'requested_at' => now()])->save();
    $account = CandidatePortalAccount::factory()->create(['candidate_id' => $candidate->id]);
    test()->actingAs($account, 'candidate');

    return $account;
}

function onboardingDetailsOf(CandidateJoining $joining): array
{
    return CandidateOnboardingDetail::query()->where('candidate_id', $joining->candidateApplication->candidate_id)->sole()->details();
}

/**
 * @param  array<string, mixed>  $change  sections to replace
 */
function onboardingChange(CandidateJoining $joining, array $change): void
{
    CandidateOnboardingDetail::query()->where('candidate_id', $joining->candidateApplication->candidate_id)->sole()
        ->update(['details_encrypted' => [...CandidateOnboardingDetailFactory::complete(), ...$change]]);
}

describe('the preboarding link', function (): void {
    test('the recruiter sends it; a candidate without a password starts by setting one, and is then taken to the form', function (): void {
        Mail::fake();
        $joining = HumiqWorld::readyForHandover(hasJoined: false);
        $this->actingAs($this->humiq->admin);

        Livewire::test(ViewCandidateJoining::class, ['record' => $joining->getRouteKey()])
            ->callAction('requestPreboarding')->assertNotified('Preboarding link sent');

        $account = CandidatePortalAccount::query()->sole();
        $link = null;
        Mail::assertQueued(CandidatePreboardingLink::class, function (CandidatePreboardingLink $mail) use (&$link): bool {
            $link = $mail->url;
            // What the email asks for is what the form asks for.
            $mail->assertSeeInHtml('PAN and Aadhaar number')->assertDontSeeInHtml('last four');

            return $mail->hasTo('asha.verma@example.com') && ! $mail->hasPassword;
        });
        Mail::assertQueuedCount(1);

        auth()->logout();
        $this->post($link, ['password' => 'Secret#12345', 'password_confirmation' => 'Secret#12345'])->assertRedirect(route('portal.preboarding.show'));
        $this->assertAuthenticatedAs($account, 'candidate');
        $this->get(route('portal.preboarding.show'))->assertOk()->assertSee('Personal details');
    });

    test('it is not sent for somebody who is no longer to join, nor without an email address', function (Closure $change, string $why): void {
        Mail::fake();
        $joining = HumiqWorld::readyForHandover(hasJoined: false);
        lifecycleFixture(fn () => $change($joining));

        expect(fn () => app(CandidateOnboardingService::class)->request($joining->fresh(), null))->toThrow(DomainException::class, $why);
        Mail::assertNothingQueued();
    })->with([
        'dropped out' => [fn (CandidateJoining $joining) => $joining->forceFill(['status' => JoiningStatus::Dropout])->save(), 'The joining is Dropout'],
        'no email' => [fn (CandidateJoining $joining) => $joining->candidateApplication->candidate->update(['email' => null]), 'needs a valid email address'],
    ]);

    test('the form exists only for a candidate who was asked', function (): void {
        $joining = HumiqWorld::readyForHandover(hasJoined: false);
        $this->get(route('portal.preboarding.show'))->assertRedirect(route('portal.login'));

        $this->actingAs(CandidatePortalAccount::factory()->create(['candidate_id' => $joining->candidateApplication->candidate_id]), 'candidate');

        $this->get(route('portal.preboarding.show'))->assertNotFound();
        $this->put(route('portal.preboarding.update', 'personal'), ['personal' => ['nationality' => 'Indian']])->assertNotFound();
    });
});

describe('what the candidate fills in', function (): void {
    test('every section is kept, encrypted; identity numbers are never shown back in full and stay when left empty', function (): void {
        $joining = HumiqWorld::readyForHandover(hasJoined: false);
        $account = onboardingCandidate($joining);
        $full = CandidateOnboardingDetailFactory::complete();

        foreach (['personal', 'education', 'previous_employment'] as $section) {
            $this->put(route('portal.preboarding.update', $section), [$section => $full[$section]])->assertRedirect()->assertSessionHasNoErrors();
        }

        $this->put(route('portal.preboarding.update', 'address'), ['address' => ['current' => $full['address']['current']], 'same_address' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->put(route('portal.preboarding.update', 'family'), Arr::only($full, ['family', 'emergency_contact']))->assertRedirect()->assertSessionHasNoErrors();
        $this->put(route('portal.preboarding.update', 'statutory'), ['statutory' => ['pan' => ' abcpv1234f ', 'aadhaar_reference' => '1234 1234-1234']])->assertRedirect()->assertSessionHasNoErrors();
        $this->put(route('portal.preboarding.update', 'statutory'), ['statutory' => ['pan' => '', 'uan' => '1002 0030 0400']])->assertRedirect()->assertSessionHasNoErrors();

        expect(onboardingDetailsOf($joining))->toEqual([...$full, 'is_fresher' => false])
            ->and((string) DB::table('candidate_onboarding_details')->value('details_encrypted'))->not->toContain('ABCPV1234F')->not->toContain('123412341234')
            ->and(AuditLog::query()->where('action', 'onboarding_details_updated')->get())->toHaveCount(7)
            ->each(fn ($log) => $log->actor_type->toBe($account->getMorphClass())->user_id->toBeNull())
            ->and(AuditLog::query()->pluck('changes')->toJson())->not->toContain('ABCPV1234F')->not->toContain('123412341234');

        $this->get(route('portal.preboarding.edit', 'statutory'))->assertOk()->assertSee(['ends in 234F', 'ends in 1234'])->assertDontSee('ABCPV1234F')->assertDontSee('123412341234');
        $this->get(route('portal.preboarding.edit', 'address'))->assertOk()->assertSee('12 Residency Road');
    });

    test('a half-filled section can be saved, and another row added', function (): void {
        $joining = HumiqWorld::readyForHandover(hasJoined: false);
        onboardingCandidate($joining);

        $this->put(route('portal.preboarding.update', 'education'), ['education' => [['qualification' => 'B.Tech'], ['qualification' => '']], 'add' => 'education'])
            ->assertRedirect(route('portal.preboarding.edit', ['education', 'rows' => 2]));

        expect(onboardingDetailsOf($joining)['education'])->toHaveCount(1);
        $this->get(route('portal.preboarding.edit', ['education', 'rows' => 2]))->assertOk()->assertSee('education[1][qualification]', false);
        $this->get(route('portal.preboarding.show'))->assertSee('school, college or institute');
    });

    test('an Aadhaar number typed beside a mistake is not left in the session', function (): void {
        onboardingCandidate(HumiqWorld::readyForHandover(hasJoined: false));

        $this->from(route('portal.preboarding.edit', 'statutory'))
            ->put(route('portal.preboarding.update', 'statutory'), ['statutory' => ['pan' => 'ABC123', 'aadhaar_reference' => '123412341234', 'uan' => '100200300400']])
            ->assertSessionHasErrors('statutory.pan');

        expect(session()->getOldInput('statutory'))->toBe(['pan' => 'ABC123', 'uan' => '100200300400']);
    });

    test('a value that is not well formed is refused by name and nothing is kept', function (string $section, array $data, string $field): void {
        $joining = HumiqWorld::readyForHandover(hasJoined: false);
        onboardingCandidate($joining);

        $this->from(route('portal.preboarding.edit', $section))->put(route('portal.preboarding.update', $section), $data)
            ->assertRedirect(route('portal.preboarding.edit', $section))->assertSessionHasErrors($field);

        expect(onboardingDetailsOf($joining))->toBe([]);
    })->with([
        'PAN' => ['statutory', ['statutory' => ['pan' => 'ABC123']], 'statutory.pan'],
        'only the last digits of the Aadhaar number' => ['statutory', ['statutory' => ['aadhaar_reference' => '1234']], 'statutory.aadhaar_reference'],
        'birth date to come' => ['personal', ['personal' => ['date_of_birth' => '2030-01-01']], 'personal.date_of_birth'],
        'unknown gender' => ['personal', ['personal' => ['gender' => 'x']], 'personal.gender'],
        'Indian PIN code' => ['address', ['address' => ['current' => ['country_code' => 'IN', 'postal_code' => '12']]], 'address.current.postal_code'],
        'left before starting' => ['previous_employment', ['previous_employment' => [['employer' => 'A', 'from_date' => '2024-01-01', 'to_date' => '2023-01-01']]], 'previous_employment.0.to_date'],
        'finished studies before starting them' => ['education', ['education' => [['qualification' => 'B.Tech', 'year_started' => 2019, 'year_of_completion' => 2018]]], 'education.0.year_started'],
        'too many rows' => ['family', ['family' => array_fill(0, OnboardingSections::MAX_ROWS + 1, ['name' => 'A'])], 'family'],
    ]);

    test('the same address twice names a mistake in it once', function (): void {
        onboardingCandidate(HumiqWorld::readyForHandover(hasJoined: false));

        $this->put(route('portal.preboarding.update', 'address'), ['address' => ['current' => ['country_code' => 'IN', 'postal_code' => '12']], 'same_address' => '1'])
            ->assertSessionHasErrors(['address.current.postal_code' => 'The current address: PIN code is not valid: six digits in India.'])
            ->assertSessionDoesntHaveErrors('address.permanent.postal_code');
    });

    test('they submit once nothing is missing; the form then closes, the documents count as submitted and the recruiter is told', function (): void {
        $joining = HumiqWorld::readyForHandover(hasJoined: false);
        $recruiter = User::factory()->create(['employee_id' => $joining->candidateApplication->recruiter_id])->assignRole('recruiter');
        CandidateDocument::query()->where('document_type', DocumentType::AddressProof)->sole()->update(['status' => DocumentStatus::Submitted]);
        $joining->refresh()->update(['documents_status' => DocumentStatus::Pending]);
        onboardingCandidate($joining);

        $this->post(route('portal.preboarding.submit'))->assertSessionHasErrors('preboarding');
        expect(CandidateOnboardingDetail::query()->sole()->submitted_at)->toBeNull();

        onboardingChange($joining, []);
        $this->post(route('portal.preboarding.submit'))->assertRedirect()->assertSessionHasNoErrors();

        expect(CandidateOnboardingDetail::query()->sole()->submitted_at)->not->toBeNull()
            ->and($joining->fresh()->documents_status)->toBe(DocumentStatus::Submitted)
            ->and($recruiter->notifications()->get()->pluck('data.title'))->toContain('[Joining] Joining details submitted');

        $this->put(route('portal.preboarding.update', 'personal'), ['personal' => ['nationality' => 'Other']])->assertSessionHasErrors('preboarding');
        expect(onboardingDetailsOf($joining)['personal']['nationality'])->toBe('Indian');
    });
});

describe('the recruiter\'s page', function (): void {
    test('it keeps the candidate\'s details and the employment details together', function (): void {
        HumiqCatalogue::factory()->create(['integration_connection_id' => $this->humiq->connection->id]);
        $joining = HumiqWorld::readyForHandover();
        onboardingChange($joining, ['statutory' => []]);
        $manager = Employee::factory()->create();
        $night = Shift::factory()->night()->create();
        $this->actingAs($this->humiq->admin);

        Livewire::test(OnboardingDetails::class, ['record' => $joining->getRouteKey()])
            ->assertSee('KYC and statutory numbers: PAN')
            ->assertSee('Choose the grade')
            ->fillForm(['statutory.pan' => 'abcpv1234f', 'statutory.aadhaar_reference' => '1234 1234 1234', 'humiq_grade_code' => 'G2', 'humiq_position.employee_category' => 'WORKER',
                'humiq_position.team' => 'PLAT', 'reporting_manager_id' => $manager->id, 'shift_id' => $night->id])
            ->call('save')->assertHasNoFormErrors()->assertNotified('Onboarding details saved')
            ->assertDontSee('KYC and statutory numbers: PAN');

        expect(onboardingDetailsOf($joining)['statutory'])->toMatchArray(['pan' => 'ABCPV1234F', 'aadhaar_reference' => '123412341234'])
            ->and($joining->fresh())->shift_id->toBe($night->id)->reporting_manager_id->toBe($manager->id)
            ->humiq_position->toEqual(['employee_category' => 'WORKER', 'team' => 'PLAT'])
            ->and($joining->fresh()->offer->humiq_grade_code)->toBe('G2')
            ->and(HumiqHandover::query()->exists())->toBeFalse();
    });

    test('a value that is not well formed shows on its own field', function (): void {
        $joining = HumiqWorld::readyForHandover();
        $this->actingAs($this->humiq->admin);

        Livewire::test(OnboardingDetails::class, ['record' => $joining->getRouteKey()])
            ->fillForm(['statutory.pan' => 'NOPE'])->call('save')->assertHasErrors('data.statutory.pan');

        expect(onboardingDetailsOf($joining)['statutory']['pan'])->toBe('ABCPV1234F');
    });

    test('it is out of reach for a manager of another team and for somebody who may not change joinings', function (): void {
        $url = CandidateJoiningResource::getUrl('onboarding', ['record' => HumiqWorld::readyForHandover()]);

        $this->actingAs(User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('manager'))->get($url)->assertNotFound();

        $this->humiq->admin->roles->each(fn ($role) => $role->revokePermissionTo('joining.confirm'));
        $this->actingAs($this->humiq->admin->fresh())->get($url)->assertForbidden();
    });
});

describe('the hand-over', function (): void {
    test('it waits for every detail HR needs, and says which', function (Closure $change, string $problem): void {
        HumiqCatalogue::factory()->create(['integration_connection_id' => $this->humiq->connection->id]);
        $joining = HumiqWorld::readyForHandover();
        $joining->offer->update(['humiq_grade_code' => 'G1']);
        $change($joining);

        expect(fn () => app(HumiqHandovers::class)->handOver($joining->fresh(), $this->humiq->admin))->toThrow(DomainException::class, $problem)
            ->and(HumiqHandover::query()->exists())->toBeFalse()
            ->and(HumiqWorld::sentEvents())->toBe([]);
    })->with([
        'nothing filled in' => [fn (CandidateJoining $joining) => CandidateOnboardingDetail::query()->delete(), 'Personal details: Date of birth, Gender, Marital status, Nationality.'],
        'no address' => [fn (CandidateJoining $joining) => onboardingChange($joining, ['address' => []]), 'Address: Current address: address line 1, Current address: city, Current address: state, Current address: PIN code'],
        'no family' => [fn (CandidateJoining $joining) => onboardingChange($joining, ['family' => []]), 'Family: at least one family member.'],
        'an unfinished contact' => [fn (CandidateJoining $joining) => onboardingChange($joining, ['emergency_contact' => [['name' => 'R', 'relation' => 'Father']]]), 'Emergency contact: phone.'],
        'no studies' => [fn (CandidateJoining $joining) => onboardingChange($joining, ['education' => []]), 'Education: at least one qualification.'],
        'no earlier job and not a fresher' => [fn (CandidateJoining $joining) => onboardingChange($joining, ['previous_employment' => []]), 'Experience: at least one employer'],
        'no PAN' => [fn (CandidateJoining $joining) => onboardingChange($joining, ['statutory' => ['aadhaar_reference' => '123412341234']]), 'KYC and statutory numbers: PAN.'],
        'an Aadhaar number saved when only its last digits were asked for' => [fn (CandidateJoining $joining) => onboardingChange($joining, ['statutory' => ['pan' => 'ABCPV1234F', 'aadhaar_reference' => '1234']]), 'KYC and statutory numbers: Aadhaar number.'],
        'address proof refused' => [fn (CandidateJoining $joining) => CandidateDocument::query()->where('document_type', DocumentType::AddressProof)->update(['status' => DocumentStatus::Rejected]), 'Documents: Address proof.'],
        'no shift' => [function (CandidateJoining $joining): void {
            $joining->update(['shift_id' => null]);
            $joining->candidateApplication->requisition->update(['shift_id' => null]);
        }, 'Choose the shift.'],
        'no reporting manager' => [fn (CandidateJoining $joining) => $joining->candidateApplication->requisition->update(['reporting_manager_id' => null, 'hiring_manager_id' => null]), 'Choose the reporting manager.'],
        'no grade' => [fn (CandidateJoining $joining) => $joining->offer->update(['humiq_grade_code' => null]), 'Choose the grade.'],
        'no employee category' => [fn (CandidateJoining $joining) => $joining->update(['humiq_position' => null]), 'Choose the employee category.'],
    ]);

    test('the hand-over window asks for the employment details that are still open', function (): void {
        HumiqCatalogue::factory()->create(['integration_connection_id' => $this->humiq->connection->id]);
        $joining = HumiqWorld::readyForHandover();
        $joining->update(['humiq_position' => null]);
        $this->actingAs($this->humiq->admin);

        Livewire::test(ViewCandidateJoining::class, ['record' => $joining->getRouteKey()])
            ->mountAction('handOverToHumiq')->callMountedAction()
            ->assertHasFormErrors(['humiq_grade_code' => 'required', 'humiq_position.employee_category' => 'required'])
            ->fillForm(['humiq_grade_code' => 'G1', 'humiq_position' => ['employee_category' => 'STAFF']])->callMountedAction()
            ->assertHasNoErrors()->assertNotified('Hand-over HO-2026-000001 sent to HumIQ');

        expect(HumiqWorld::sentEvents()[0]['data']['position']['codes'])->toMatchArray(['grade' => 'G1', 'employee_category' => 'STAFF']);
    });

    test('a first job needs neither an employer nor a letter from one', function (): void {
        $joining = HumiqWorld::readyForHandover();
        onboardingChange($joining, ['is_fresher' => true, 'previous_employment' => []]);
        CandidateDocument::query()->where('document_type', DocumentType::ExperienceLetter)->delete();

        app(HumiqHandovers::class)->handOver($joining->fresh(), $this->humiq->admin);
        $onboarding = HumiqWorld::sentEvents()[0]['data']['onboarding'];

        expect($onboarding['personal']['is_fresher'])->toBeTrue()->and($onboarding)->not->toHaveKey('previous_employment');
    });

    test('a fresher who passed over the "first job" tick is not asked for an experience letter', function (?bool $formSaysFresher, ?float $years, bool $isFresher): void {
        $joining = HumiqWorld::readyForHandover();
        $candidate = $joining->candidateApplication->candidate;
        $candidate->update(['total_experience' => $years, 'relevant_experience' => null, 'current_salary' => null]);
        onboardingChange($joining, ['is_fresher' => false, 'previous_employment' => []]);
        CandidateDocument::query()->where('document_type', DocumentType::ExperienceLetter)->delete();

        if ($formSaysFresher !== null) {
            $details = CandidateInformationSheetFactory::details('Asha Verma', '9810000001', 'asha.verma@example.com');
            CandidateInformationSheet::factory()->received()->create(['candidate_id' => $candidate->id,
                'details_encrypted' => $formSaysFresher ? [...$details, 'is_fresher' => true, 'employment' => [], 'references' => []] : $details]);
        }

        $onboarding = app(CandidateOnboardingService::class);
        $asksForLetter = collect($onboarding->documentPlaces($candidate->fresh()))->pluck('type')->contains(DocumentType::ExperienceLetter);
        $missing = $onboarding->missing($candidate->fresh(), ['previous_employment', OnboardingSections::DOCUMENTS]);

        expect($asksForLetter)->toBe(! $isFresher)->and($missing === [])->toBe($isFresher);

        $this->actingAs($this->humiq->admin);
        Livewire::test(OnboardingDetails::class, ['record' => $joining->getRouteKey()])->assertSchemaStateSet(['is_fresher' => $isFresher]);

        if ($isFresher) {
            app(HumiqHandovers::class)->handOver($joining->fresh(), $this->humiq->admin);
            expect(HumiqWorld::sentEvents()[0]['data']['onboarding']['personal']['is_fresher'])->toBeTrue();
        }
    })->with([
        'their information form says fresher' => [true, null, true],
        'their information form says experienced' => [false, 0.0, false],
        'no form, their record says no experience' => [null, 0.0, true],
        'no form, their record says two years' => [null, 2.0, false],
        'nothing is known' => [null, null, false],
    ]);

    test('an employer in the joining details counts more than an earlier "fresher"', function (): void {
        $joining = HumiqWorld::readyForHandover();
        $candidate = $joining->candidateApplication->candidate;
        $candidate->update(['total_experience' => 0, 'relevant_experience' => null, 'current_salary' => null]);
        CandidateDocument::query()->where('document_type', DocumentType::ExperienceLetter)->delete();

        expect(app(CandidateOnboardingService::class)->missing($candidate->fresh(), [OnboardingSections::DOCUMENTS]))
            ->toBe([OnboardingSections::DOCUMENTS => ['Experience or relieving letter']]);
    });

    test('HumIQ receives every detail, the employment details under its own codes, and never bank details', function (): void {
        HumiqCatalogue::factory()->create(['integration_connection_id' => $this->humiq->connection->id]);
        $joining = HumiqWorld::readyForHandover();
        $details = CandidateOnboardingDetailFactory::complete();

        app(HumiqHandovers::class)->handOver($joining, $this->humiq->admin, ['humiq_grade_code' => 'G1', 'humiq_position' => ['employee_category' => 'STAFF', 'team' => 'PLAT']]);
        $data = HumiqWorld::sentEvents()[0]['data'];

        expect($data['candidate'])->toMatchArray(['date_of_birth' => '1996-04-18', 'gender' => 'female'])
            ->and($data['position'])->toMatchArray(['shift' => 'General', 'employee_category' => 'Staff', 'team' => 'Platform', 'grade' => 'Grade 1', 'division' => null])
            ->and($data['position']['codes'])->toMatchArray(['shift' => 'GEN', 'employee_category' => 'STAFF', 'team' => 'PLAT', 'grade' => 'G1', 'division' => null])
            ->and($data['manager'])->toBe(['employee_code' => 'EMP00012', 'email' => 'manager@acme.example.com'])
            ->and($data['onboarding'])->toEqual([
                'personal' => ['salutation' => 'ms', 'marital_status' => 'single', 'nationality' => 'Indian', 'blood_group' => 'O+', 'is_fresher' => false],
                'address' => [['type' => 'current', ...$details['address']['current']], ['type' => 'permanent', ...$details['address']['permanent']]],
                ...Arr::only($details, ['emergency_contact', 'family', 'education', 'previous_employment']),
                'statutory' => ['pan' => 'ABCPV1234F', 'aadhaar_reference' => '123412341234', 'uan' => '100200300400'],
            ])
            ->and(json_encode($data))->not->toContain('bank');
    });

    test('nothing personal leaves before the hand-over is approved', function (): void {
        $offer = HumiqWorld::offer();
        CandidateOnboardingDetail::factory()->create(['candidate_id' => $offer->candidateApplication->candidate_id]);

        $this->humiq->release($offer);
        app(CandidateOnboardingService::class)->save($offer->candidateApplication->candidate, ['statutory' => ['pan' => 'ABCPV9999F']]);
        $sent = HumiqWorld::sentEvents();

        expect(array_column($sent, 'event_type'))->toBe(['offer.released'])
            ->and($sent[0]['data'])->not->toHaveKey('onboarding')
            ->and($sent[0]['data']['candidate'])->toMatchArray(['date_of_birth' => null, 'gender' => null]);
    });

    test('a change after the hand-over reaches HumIQ', function (): void {
        $joining = HumiqWorld::readyForHandover();
        $handovers = app(HumiqHandovers::class);
        $handovers->handOver($joining, $this->humiq->admin);
        $candidate = $joining->candidateApplication->candidate;

        app(CandidateOnboardingService::class)->save($candidate, ['statutory' => ['pan' => 'ABCPV9999F', 'aadhaar_reference' => '123412341234']]);
        $handovers->saveEmployment($joining->fresh(), $this->humiq->admin, ['shift_id' => Shift::factory()->create(['name' => 'Night', 'code' => 'NGT'])->id]);
        // Saving the same again says nothing.
        $handovers->saveEmployment($joining->fresh(), $this->humiq->admin, ['shift_id' => $joining->fresh()->shift_id]);
        $sent = HumiqWorld::sentEvents();

        expect(array_column($sent, 'event_type'))->toBe(['candidate.handed_over', 'candidate.updated', 'offer.revised'])
            ->and($sent[1]['data']['onboarding']['statutory']['pan'])->toBe('ABCPV9999F')
            ->and($sent[2]['data']['position']['shift'])->toBe('Night');
    });

    test('the connection\'s settings choose the details; what HumIQ itself requires is always needed', function (): void {
        HumiqCatalogue::factory()->create(['integration_connection_id' => $this->humiq->connection->id, 'lists' => [...HumiqCatalogueFactory::lists(),
            'onboarding' => ['required' => ['family'], 'required_position' => ['cost_centre'], 'options' => ['family_relation' => ['guardian' => 'Guardian']]]]]);
        $joining = HumiqWorld::readyForHandover();
        CandidateOnboardingDetail::query()->delete();
        $joining->update(['humiq_position' => null]);

        app(HumiqConnectionService::class)->configure($this->humiq->admin, ['base_url' => 'https://humiq.example.com', 'system_code' => 'rms', 'handover_details' => []]);
        app(HumiqCatalogues::class)->forget();
        $handovers = app(HumiqHandovers::class);

        expect($handovers->problems($joining->fresh()))->toBe(['Family: at least one family member.'])
            ->and($handovers->placement($joining->fresh())->placeProblems($handovers->required()))->toBe(['Choose the cost centre.'])
            // HumIQ's own choices replace RMS's.
            ->and(OnboardingSections::options('family_relation'))->toBe(['guardian' => 'Guardian'])
            ->and(OnboardingSections::options('gender'))->toHaveKey('female');
    });

    test('an older HumIQ, without the new lists, still gets its hand-over', function (): void {
        HumiqCatalogue::factory()->create(['integration_connection_id' => $this->humiq->connection->id,
            'lists' => Arr::except(HumiqCatalogueFactory::lists(), ['shift', 'employee_category', 'business_unit', 'division', 'team', 'cost_centre', 'work_mode'])]);
        $joining = HumiqWorld::readyForHandover();
        $joining->update(['humiq_position' => null]);

        app(HumiqHandovers::class)->handOver($joining->fresh(), $this->humiq->admin, ['humiq_grade_code' => 'G1']);

        expect(HumiqWorld::sentEvents()[0]['data']['position'])->toMatchArray(['shift' => 'General', 'employee_category' => null]);
    });
});

test('a candidate reads and changes only their own details', function (): void {
    $joining = HumiqWorld::readyForHandover();
    $other = HumiqWorld::offer(OfferStatus::Released);
    app(OfferService::class)->moveTo($other, OfferStatus::Accepted, $this->humiq->releaser);
    $candidate = $other->candidateApplication->candidate;
    // The accepted offer asked them, and opened their access to the portal.
    $this->actingAs(CandidatePortalAccount::query()->where('candidate_id', $candidate->id)->sole(), 'candidate');

    $this->get(route('portal.preboarding.edit', 'address'))->assertOk()->assertDontSee('12 Residency Road');
    $this->put(route('portal.preboarding.update', 'personal'), ['candidate_id' => $joining->candidateApplication->candidate_id, 'personal' => ['nationality' => 'Nepali']])->assertRedirect()->assertSessionHasNoErrors();

    expect(onboardingDetailsOf($joining)['personal']['nationality'])->toBe('Indian')
        ->and($candidate->onboardingDetail()->sole()->details()['personal']['nationality'])->toBe('Nepali');
});
