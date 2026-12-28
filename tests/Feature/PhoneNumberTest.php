<?php

use App\Enums\CommunicationChannel;
use App\Enums\DuplicateMatchType;
use App\Enums\PreferenceStatus;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Models\Candidate;
use App\Models\Employee;
use App\Models\User;
use App\Services\CandidateDuplicateDetector;
use App\Services\CandidateSearchTerm;
use App\Services\Communication\CommunicationPreferenceService;
use App\Services\Communication\CommunicationService;
use App\Services\PhoneNumber;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

/*
 * Clients are in several countries (owner, 2026-12-19): a number without a country code belongs to the client's own
 * country, one from abroad keeps its code, and a number that cannot be completed is never guessed.
 */
test('a number becomes the full international number of the country it is read in', function (string $country, string $number, ?string $full): void {
    expect(PhoneNumber::international($number, $country))->toBe($full);
})->with([
    'India, ten digits' => ['IN', '98765 43210', '+919876543210'],
    'India, starting like its own code' => ['IN', '9123456789', '+919123456789'],
    'India, the code without +' => ['IN', '919876543210', '+919876543210'],
    'India, +91 and a 0' => ['IN', '+91 09876543210', '+919876543210'],
    'Emirates, as dialled at home' => ['AE', '050 123 4567', '+971501234567'],
    'Emirates, without the 0' => ['AE', '501234567', '+971501234567'],
    'Emirates, with 00971' => ['AE', '00971 50 123 4567', '+971501234567'],
    'Singapore' => ['SG', '8123 4567', '+6581234567'],
    'United Kingdom, the 0 in brackets' => ['GB', '+44 (0)7911 123456', '+447911123456'],
    'United States' => ['US', '(415) 555-2671', '+14155552671'],
    'from abroad, in India' => ['IN', '+65 8123 4567', '+6581234567'],
    'from abroad with only the + forgotten' => ['IN', '971501234567', '+971501234567'],
    'from India, in the Emirates' => ['AE', '+91 98765 43210', '+919876543210'],
    'a digit too many' => ['IN', '98765432101', null],
    'too short' => ['IN', '98765', null],
    'another country\'s number without its code' => ['AE', '9876543210', null],
    'a country without a rule, no code' => ['RU', '9121234567', null],
    'a country without a rule, with the code' => ['RU', '+7 912 123 4567', '+79121234567'],
]);

test('a number typed for an Indian client has ten digits, or starts with + when it is from abroad', function (string $typed, ?string $kept): void {
    expect(PhoneNumber::isMobile($typed, 'IN'))->toBe($kept !== null)
        ->and(PhoneNumber::isContact($typed, 'IN'))->toBe($kept !== null)
        ->and(PhoneNumber::isMobile((string) PhoneNumber::stored($typed, 'IN'), 'IN'))->toBe($kept !== null)
        ->and($kept === null || PhoneNumber::stored($typed, 'IN') === $kept)->toBeTrue();
})->with([
    'ten digits' => ['98765 43210', '9876543210'],
    'with 0 in front' => ['098765 43210', '9876543210'],
    'with +91 in front' => ['+91 98765 43210', '9876543210'],
    'from abroad with +' => ['+94 71 234 5678', '+94712345678'],
    'eleven digits' => ['97172347345', null],
    'eleven digits that would be a number in Sri Lanka' => ['94712345678', null],
    'twelve digits that would be a number in the Emirates' => ['971501234567', null],
]);

test('only an Indian client\'s form holds a mobile number to ten digits', function (): void {
    expect(PhoneNumber::formRule('IN')['digits'])->toBe(10)
        ->and(PhoneNumber::formRule('AE')['digits'])->toBeNull()
        ->and(PhoneNumber::isMobile('919876543210', 'AE'))->toBeTrue();
});

test('a message to a number abroad goes to that number, not to an Indian one made of its last ten digits', function (): void {
    $candidate = Candidate::factory()->create(['mobile' => '+971 50 123 4567']);

    expect(app(CommunicationService::class)->recipientFor($candidate, CommunicationChannel::Sms))->toBe('+971501234567');
});

test('numbers saved before are compared in full after the migration; Indian ones are left alone', function (): void {
    $indian = Candidate::factory()->create(['mobile' => '+91 98765 43210']);
    $abroad = Candidate::factory()->create(['mobile' => '+971 50 123 4567', 'alternate_mobile' => '+65 8123 4567']);
    DB::table('candidates')->where('id', $abroad->id)->update(['mobile_normalized' => '1501234567', 'alternate_mobile_normalized' => '6581234567']);

    (require database_path('migrations/2026_12_19_130000_compare_mobile_numbers_from_abroad_in_full.php'))->up();

    expect($indian->fresh()->mobile_normalized)->toBe('9876543210')
        ->and($abroad->fresh())->mobile_normalized->toBe('+971501234567')->alternate_mobile_normalized->toBe('+6581234567');
});

describe('a client in the Emirates', function (): void {
    beforeEach(function (): void {
        $this->tenant->update(['country' => 'AE']);
        $this->actInTenant($this->tenant);
    });

    test('is messaged on its own numbers, and nobody is messaged on a number that is incomplete', function (): void {
        $recipient = fn (string $mobile): ?string => app(CommunicationService::class)->recipientFor(Candidate::factory()->create(['mobile' => $mobile]), CommunicationChannel::WhatsApp);

        expect($recipient('050 123 4567'))->toBe('+971501234567')
            ->and($recipient('+91 98765 43210'))->toBe('+919876543210')
            ->and($recipient('9876543211'))->toBeNull();
    });

    test('finds the same person however the number is written', function (string $written): void {
        $candidate = Candidate::factory()->create(['mobile' => '050 123 4567']);
        Candidate::factory()->create(['mobile' => '050 123 4568']);

        $match = app(CandidateDuplicateDetector::class)->detect(['mobile' => $written])->sole();
        $query = Candidate::query();

        expect($match->candidate->is($candidate))->toBeTrue()
            ->and($match->type)->toBe(DuplicateMatchType::NormalizedMobile)
            ->and(CandidateSearchTerm::applyExact($query, $written))->toBeTrue()
            ->and($query->sole()->is($candidate))->toBeTrue();
    })->with(['0501234567', '501234567', '+971 50 123 4567', '00971501234567']);

    test('a "stop" reply from its number opts that candidate out', function (): void {
        config(['services.whatsapp_cloud' => ['token' => 't', 'phone_number_id' => '1', 'app_secret' => 'app-secret', 'verify_token' => 'verify-me', 'api_version' => 'v20.0']]);
        $candidate = Candidate::factory()->create(['mobile' => '050 123 4567']);
        $body = json_encode(['entry' => [['changes' => [['value' => ['messages' => [['id' => 'wamid.in.1', 'from' => '971501234567', 'timestamp' => (string) now()->timestamp, 'text' => ['body' => 'stop']]]]]]]]]);

        $this->call('POST', route('webhooks.communications', 'whatsapp_cloud'), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'app-secret')], $body)->assertOk();

        expect(app(CommunicationPreferenceService::class)->statusFor($candidate->fresh(), CommunicationChannel::WhatsApp))->toBe(PreferenceStatus::OptedOut);
    });

    test('opens WhatsApp on the full number, and offers no chat for an incomplete one', function (): void {
        $this->seed(RolePermissionSeeder::class);
        actingAs(User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro'));
        $page = fn (string $mobile) => $this->get(CandidateResource::getUrl('view', ['record' => Candidate::factory()->create(['mobile' => $mobile])]))->assertOk();

        $page('050 123 4567')->assertSee('"https://wa.me/971501234567?text=', false);
        $page('9876543210')->assertSee('9876543210')->assertDontSee('wa.me');
    });
});
