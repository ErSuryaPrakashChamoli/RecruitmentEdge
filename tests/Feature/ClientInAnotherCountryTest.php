<?php

use App\Enums\DocumentType;
use App\Enums\JobPostingStatus;
use App\Enums\OfferStatus;
use App\Enums\RequisitionStatus;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\CandidateJoinings\Pages\OnboardingDetails;
use App\Filament\Resources\Locations\Pages\CreateLocation;
use App\Filament\Resources\Offers\Pages\EditOffer;
use App\Filament\Resources\Offers\Pages\ListOffers;
use App\Filament\Support\ProfileOptionLists;
use App\Mail\CandidatePreboardingLink;
use App\Models\Candidate;
use App\Models\CandidateOnboardingDetail;
use App\Models\CandidatePortalAccount;
use App\Models\CandidateSource;
use App\Models\Employee;
use App\Models\JobPosting;
use App\Models\Location;
use App\Models\Offer;
use App\Models\RecruitmentRequisition;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ClientCurrency;
use App\Services\ClientRegion;
use App\Services\Distribution\JobDistributionService;
use App\Services\Identity\EmployeeLifecycleService;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferService;
use App\Services\OnboardingSections;
use App\Services\TemplateLibrary\JobDescriptionContent;
use App\Services\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Factories\CandidateOnboardingDetailFactory;
use Database\Seeders\RecruitmentReferenceDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Filament\Forms\Components\Select;
use Livewire\Livewire;
use Tests\Feature\Api\HumiqWorld;

use function Pest\Laravel\actingAs;

/*
 * Clients work in any country (owner, 2026-12-19): their own currency, their own calendar day, and the papers and
 * addresses people have there. What an Indian client sees is covered by the tests of each feature and stays as it was.
 */
const EMIRATES = ['country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai'];
const UNITED_STATES = ['country' => 'US', 'currency' => 'USD', 'timezone' => 'America/New_York'];

describe('amounts', function (): void {
    test('are written in the client\'s own currency, with its commas', function (array $region, ?int $decimals, string $written, string $typed, string $symbol): void {
        $this->tenant->update($region);

        expect(str_replace("\u{a0}", ' ', ClientCurrency::format(1234567.5, $decimals)))->toBe($written)
            ->and(ClientCurrency::typed(1234567.5))->toBe($typed)
            ->and(ClientCurrency::symbol())->toBe($symbol);
    })->with([
        'India' => [[], null, '₹12,34,567.50', '12,34,567.5', '₹'],
        'Emirates' => [EMIRATES, null, 'AED 1,234,567.50', '1,234,567.5', 'AED'],
        'United States' => [UNITED_STATES, 0, '$1,234,568', '1,234,567.5', '$'],
        'Japan, no decimals' => [['country' => 'JP', 'currency' => 'JPY'], null, '¥1,234,568', '1,234,567.5', '¥'],
        'Kuwait, three decimals' => [['country' => 'KW', 'currency' => 'KWD'], null, 'KWD 1,234,567.500', '1,234,567.5', 'KWD'],
    ]);

    test('a list shows them and a form takes them in that currency', function (): void {
        $this->tenant->update(UNITED_STATES);
        $this->seed(RolePermissionSeeder::class);
        actingAs(User::factory()->create()->assignRole('chro'));
        $offer = Offer::factory()->create(['offered_ctc' => 1234567, 'variable_salary' => 100000]);

        Livewire::test(ListOffers::class)->assertSee('$1,234,567.00')->assertDontSee('₹');
        Livewire::test(EditOffer::class, ['record' => $offer->getRouteKey()])
            ->assertSet('data.offered_ctc', '1,234,567')
            ->set('data.monthly_ctc', '250,000')
            ->assertSet('data.offered_ctc', '3,000,000')
            ->assertDontSee('₹')
            ->assertDontSee('PF and other contributions');
    });
});

describe('the calendar day', function (): void {
    test('is the client\'s own, also where UTC is already on the next day', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-12-08 02:00:00', 'UTC'));

        expect(MetricPeriod::now()->toDateString())->toBe('2026-12-08');

        $this->tenant->update(UNITED_STATES);

        expect(MetricPeriod::now()->format('Y-m-d H:i'))->toBe('2026-12-07 21:00')
            ->and(MetricPeriod::day()->startInstant()->toDateTimeString())->toBe('2026-12-07 05:00:00')
            ->and(MetricPeriod::preset('today')->key())->toBe('2026-12-07..2026-12-07@America/New_York');
    });

    test('a time zone that does not exist, or no client at all, leaves the configured one', function (): void {
        Tenant::query()->whereKey($this->tenant->id)->toBase()->update(['timezone' => 'Mars/Olympus']);
        $this->actInTenant($this->tenant->fresh());

        expect(MetricPeriod::timezone())->toBe('Asia/Kolkata');

        TenantContext::current()->clear();

        expect(MetricPeriod::timezone())->toBe('Asia/Kolkata');
    });

    test('decides when an offer, a job and a last working day are over', function (): void {
        $this->tenant->update(UNITED_STATES);
        // 21:00 on 7 December in New York.
        $this->travelTo(CarbonImmutable::parse('2026-12-08 02:00:00', 'UTC'));
        $offer = Offer::factory()->create(['status' => OfferStatus::Released, 'offer_expiry' => '2026-12-07']);
        $requisition = RecruitmentRequisition::factory()->create(['status' => RequisitionStatus::Open]);
        $posting = app(JobDistributionService::class)->savePosting($requisition, ['title' => 'Sales Executive', 'description' => str_repeat('Sell travel. ', 10), 'closes_at' => '2026-12-07']);
        $posting->forceFill(['status' => JobPostingStatus::Published])->save();

        app(OfferService::class)->expireLapsedOffers();

        expect($offer->fresh()->status)->toBe(OfferStatus::Released)
            ->and($posting->fresh()->isLive())->toBeTrue()
            ->and(JobPosting::query()->live()->count())->toBe(1)
            ->and(app(JobDistributionService::class)->closeStalePostings())->toBe(0);

        $this->travelTo(CarbonImmutable::parse('2026-12-08 06:00:00', 'UTC'));
        app(OfferService::class)->expireLapsedOffers();

        expect($offer->fresh()->status)->toBe(OfferStatus::Expired)
            ->and($posting->fresh()->isLive())->toBeFalse()
            ->and(app(JobDistributionService::class)->closeStalePostings())->toBe(1);
    });

    test('somebody keeps access until their last working day ends where they work', function (string $now, int $due): void {
        $this->tenant->update(UNITED_STATES);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC'));
        $this->seed(RolePermissionSeeder::class);
        $chro = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
        app(EmployeeLifecycleService::class)->recordSeparation(Employee::factory()->create(), $chro, ['separation_date' => '2026-12-07', 'separation_reason' => 'resignation']);

        $this->travelTo(CarbonImmutable::parse($now, 'UTC'));

        expect(app(EmployeeLifecycleService::class)->dueSeparations()->count())->toBe($due);
    })->with([
        '21:00 on the day itself' => ['2026-12-08 02:00:00', 0],
        'just after midnight' => ['2026-12-08 05:10:00', 1],
    ]);

    test('the greeting follows the client\'s clock', function (): void {
        $this->tenant->update(UNITED_STATES);
        $this->seed(RolePermissionSeeder::class);
        actingAs(User::factory()->create()->assignRole('chro'));
        $this->travelTo(CarbonImmutable::parse('2026-12-08 02:00:00', 'UTC'));

        $page = app(Dashboard::class);

        expect($page->getHeading())->toStartWith('Good Evening')
            ->and((string) $page->getSubheading())->toContain('Monday, 07 December 2026');
    });
});

describe('joining details', function (): void {
    beforeEach(fn () => $this->tenant->update(EMIRATES));

    /**
     * @return array<string, mixed>
     */
    function joiningDetailsFromDubai(array $statutory = ['national_id' => '784-1990-1234567-1']): array
    {
        $address = ['address_line_1' => 'Flat 4, Marina Walk', 'address_line_2' => null, 'city' => 'Dubai', 'state' => 'Dubai', 'postal_code' => null, 'country_code' => 'AE'];

        return [...CandidateOnboardingDetailFactory::complete(), 'address' => ['current' => $address, 'permanent' => $address], 'statutory' => $statutory];
    }

    test('need a national ID or a passport number instead of PAN and Aadhaar, and no PIN code', function (): void {
        $candidate = Candidate::factory()->create();
        $papers = [DocumentType::AddressProof, DocumentType::EducationCertificate, DocumentType::ExperienceLetter];
        $missing = fn (array $statutory): array => OnboardingSections::missing($candidate, joiningDetailsFromDubai($statutory), $papers, ['address', 'statutory', 'documents']);

        expect(array_keys(OnboardingSections::fields('statutory')))->toBe(['national_id', 'passport_number', 'tax_number'])
            ->and(OnboardingSections::lines($missing([])))->toBe(['Identity and tax numbers: National ID or passport number.', 'Documents: ID proof (passport or national ID card).'])
            ->and($missing(['passport_number' => 'A1234567']))->toHaveKeys(['documents'])->not->toHaveKey('statutory')
            ->and(OnboardingSections::startingValues('address'))->toBe(['country_code' => 'AE'])
            ->and(OnboardingSections::startingValues('personal'))->toBe([])
            ->and(array_key_first(OnboardingSections::options('country')))->toBe('AE');
    });

    test('HumIQ gets the state with the address, and no number it has no place for', function (): void {
        $payload = OnboardingSections::payload(joiningDetailsFromDubai());

        expect($payload['address'][0])->toMatchArray(['type' => 'current', 'address_line_2' => 'Dubai', 'city' => 'Dubai', 'country_code' => 'AE'])->not->toHaveKey('state')
            ->and($payload)->not->toHaveKey('statutory');
    });

    test('an address in India is still checked as one', function (): void {
        $rules = fn (?string $country): array => OnboardingSections::fieldRules('address', 'postal_code', OnboardingSections::fields('address')['postal_code'], $country);

        expect(validator(['code' => '1234'], ['code' => $rules('IN')])->passes())->toBeFalse()
            ->and(validator(['code' => '1234'], ['code' => $rules(null)])->passes())->toBeTrue();
    });
});

describe('the pages for joining details', function (): void {
    beforeEach(function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 09:00:00', 'UTC'));
        $this->tenant->update(EMIRATES);
        $this->humiq = HumiqWorld::build($this->tenant);
        HumiqWorld::fakeHumiq(HumiqWorld::accepted());
        $this->joining = HumiqWorld::readyForHandover();
        $this->detail = CandidateOnboardingDetail::query()->sole();
    });

    test('the candidate is asked for a national ID or passport and a postal code, and can save them', function (): void {
        $this->detail->fill(['details_encrypted' => null, 'requested_at' => now()])->save();
        actingAs(CandidatePortalAccount::factory()->create(['candidate_id' => $this->joining->candidateApplication->candidate_id]), 'candidate');

        $this->get(route('portal.preboarding.edit', 'statutory'))->assertOk()->assertSee('Identity and tax numbers')->assertSee('Passport number')->assertDontSee('PAN')->assertDontSee('Aadhaar');
        $this->get(route('portal.preboarding.edit', 'address'))->assertOk()->assertSee('Postal code')->assertSee('<option value="AE" selected', false)->assertDontSee('PIN code');
        $this->get(route('portal.preboarding.edit', 'personal'))->assertOk()->assertDontSee('Indian');

        $address = joiningDetailsFromDubai()['address']['current'];
        $this->put(route('portal.preboarding.update', 'address'), ['address' => ['current' => $address], 'same_address' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->put(route('portal.preboarding.update', 'statutory'), ['statutory' => ['passport_number' => ' a123 4567 ']])->assertRedirect()->assertSessionHasNoErrors();

        expect($this->detail->fresh()->details())
            ->statutory->toBe(['national_id' => null, 'passport_number' => 'A1234567', 'tax_number' => null])
            ->address->toEqual(['current' => $address, 'permanent' => $address]);
    });

    test('HR sees and saves the same fields', function (): void {
        $this->detail->update(['details_encrypted' => joiningDetailsFromDubai()]);
        actingAs($this->humiq->admin);

        Livewire::test(OnboardingDetails::class, ['record' => $this->joining->getRouteKey()])
            ->assertOk()->assertSee('Identity and tax numbers')->assertDontSee('Aadhaar')->assertDontSee('PIN code')
            ->fillForm(['statutory.tax_number' => 'TRN 100200300'])
            ->call('save')->assertHasNoFormErrors();

        expect($this->detail->fresh()->details()['statutory'])->toBe(['national_id' => '784-1990-1234567-1', 'passport_number' => null, 'tax_number' => 'TRN 100200300']);
    });

    test('the email asking for them names no Indian papers', function (): void {
        $mail = new CandidatePreboardingLink('Asha Verma', 'https://example.com/start', true, '4 January 2027');

        $mail->assertSeeInHtml('national ID or passport number');
        $mail->assertDontSeeInHtml('Aadhaar');
    });
});

describe('lists', function (): void {
    test('places start with the client\'s own country', function (): void {
        $this->tenant->update(EMIRATES);
        $this->seed(RolePermissionSeeder::class);
        actingAs(User::factory()->create()->assignRole('chro'));

        expect(array_key_first(ProfileOptionLists::cities()))->toBe('United Arab Emirates')
            ->and(ProfileOptionLists::cities())->not->toHaveKey('Outside India');
        Livewire::test(CreateLocation::class)
            ->assertFormFieldExists('state', fn (Select $field): bool => array_keys($field->getOptions()) === ['Emirates'])
            ->assertFormFieldExists('country', fn (Select $field): bool => array_key_first($field->getOptions()['Common']) === 'United Arab Emirates')
            ->fillForm(['state' => 'Ajman'])
            ->assertSchemaStateSet(['country' => 'United Arab Emirates']);
    });

    test('every country with a listed entry is found under that entry', function (): void {
        $listed = array_merge(...array_values(ProfileOptionLists::COUNTRIES));
        $named = array_map(ProfileOptionLists::homeCountry(...), array_keys(ClientRegion::countries()));

        expect(array_values(array_diff($listed, $named)))->toBe([])
            ->and(ProfileOptionLists::countryCode('Hong Kong'))->toBe('HK')
            ->and(ProfileOptionLists::countryCode('Atlantis'))->toBeNull();
    });

    test('job boards that exist in India only are not offered; the others keep their codes', function (): void {
        $this->tenant->update(EMIRATES);
        (new RecruitmentReferenceDataSeeder)->run();

        expect(CandidateSource::query()->pluck('name')->all())->toContain('LinkedIn')->not->toContain('Apna')->not->toContain('WorkIndia')
            ->and(CandidateSource::query()->where('code', 'SRC-006')->value('name'))->toBe('Website');
    });
});

test('the ready-made job descriptions name Indian tax filings to Indian clients only', function (array $region, string $duty, bool $named): void {
    $this->tenant->update($region);
    $accounts = collect((new JobDescriptionContent)->all())->firstWhere('key', 'accounts_executive')['description'];

    expect($accounts)->toContain($duty)->and(str_contains($accounts, 'GST'))->toBe($named)->and(str_contains($accounts, 'Tally'))->toBe($named);
})->with([
    'India' => [[], 'Prepare data for GST and TDS filings', true],
    'Emirates' => [EMIRATES, 'Prepare data for tax filings', false],
]);

test('the job feed says the country of the job and the currency of the pay', function (array $region, ?string $office, string $country, string $pay): void {
    $this->tenant->update($region);
    $requisition = RecruitmentRequisition::factory()->create(['status' => RequisitionStatus::Open, 'salary_min' => 60000, 'salary_max' => 90000,
        'location_id' => Location::factory()->create(['country' => $office])->id]);
    $posting = app(JobDistributionService::class)->savePosting($requisition, ['title' => 'Sales Executive', 'description' => str_repeat('Sell travel. ', 10), 'show_salary' => true]);
    app(JobDistributionService::class)->publish($posting, ['career_site', 'xml_feed']);

    $job = simplexml_load_string($this->get(route('careers.feed'))->assertOk()->getContent())->job[0];

    expect((string) $job->country)->toBe($country)->and((string) $job->salary)->toBe($pay);
})->with([
    'India' => [[], 'India', 'IN', '60,000 - 90,000 INR per year'],
    'an Indian client hiring in Dubai' => [[], 'United Arab Emirates', 'AE', '60,000 - 90,000 INR per year'],
    'Emirates, the office\'s country not filled in' => [EMIRATES, null, 'AE', '60,000 - 90,000 AED per year'],
]);

test('a country brings its own currency and time zone', function (string $country, ?string $currency, ?string $timezone): void {
    expect(ClientRegion::currencyOf($country))->toBe($currency)->and(ClientRegion::timezoneOf($country))->toBe($timezone);
})->with([
    ['IN', 'INR', 'Asia/Kolkata'],
    ['AE', 'AED', 'Asia/Dubai'],
    ['US', 'USD', 'America/New_York'],
    ['GB', 'GBP', 'Europe/London'],
    'several zones, none the main one' => ['FM', 'USD', null],
    'no such country' => ['XX', null, null],
]);
