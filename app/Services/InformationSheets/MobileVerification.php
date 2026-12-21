<?php

namespace App\Services\InformationSheets;

use App\Enums\CommunicationChannel;
use App\Logging\SensitiveDataRedactor;
use App\Services\Branding;
use App\Services\Communication\CommunicationProviderManager;
use App\Services\Communication\Data\OutboundMessage;
use App\Services\Communication\OutboundGuard;
use App\Services\PhoneNumber;
use App\Services\Tenancy\TenantCache;
use App\Services\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Proves that the mobile number on the information form is the candidate's own (owner, 2026-12-20): six digits are texted
 * to it and typed back. Asked for as soon as text messages are set up; until then the form works without, and the
 * recruiter reads on it that the number was not verified.
 *
 * - Only an HMAC of the code is kept, in the cache, bound to the client and the number: 10 minutes, 5 tries, and a new
 *   code replaces the one before. The code is never logged or audited.
 * - The answer is an encrypted note for the form to send along (proof), as there is no account to remember it on. It is
 *   good for that number and client only, for as long as the phone keeps an unfinished form.
 * - When the message cannot be sent the note says so, and the form is taken without: a fault in the text messages must
 *   not keep anybody from applying.
 */
final class MobileVerification
{
    public const string MESSAGE = 'Please verify this number: press "Send code" and enter the code we text you.';

    private const int CODE_MINUTES = 10;

    private const int MAX_TRIES = 5;

    private const int MAX_CODES = 3;

    private const int MAX_CODES_A_DAY = 8;

    private const int PROOF_DAYS = 3;

    public function __construct(
        private readonly CommunicationProviderManager $providers,
        private readonly OutboundGuard $guard,
    ) {}

    public function isAvailable(): bool
    {
        return $this->providers->for(CommunicationChannel::Sms)?->isConfigured() ?? false;
    }

    /**
     * Texts a code to the number. Null when it is on its way, else the proof to go on without.
     *
     * @throws DomainException when this number has been sent too many codes
     */
    public function send(string $mobile): ?string
    {
        $key = self::key($mobile);

        foreach (["code:{$key}" => [self::MAX_CODES, self::CODE_MINUTES * 60], "code-day:{$key}" => [self::MAX_CODES_A_DAY, 86400]] as $name => [$most, $seconds]) {
            $limiter = TenantCache::key("information-form-{$name}");

            if (RateLimiter::tooManyAttempts($limiter, $most)) {
                throw new DomainException('Too many codes were sent to this number. Please try again in '.CarbonImmutable::now()->addSeconds(RateLimiter::availableIn($limiter))->diffForHumans(syntax: true).'.');
            }

            RateLimiter::hit($limiter, $seconds);
        }

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        $expires = now()->addMinutes(self::CODE_MINUTES);
        Cache::put(TenantCache::key(self::codeKey($key)), ['hash' => self::hash($key, $code), 'tries' => 0, 'expires' => $expires->getTimestamp()], $expires);

        if ($this->text((string) PhoneNumber::international($mobile), $code)) {
            return null;
        }

        Cache::forget(TenantCache::key(self::codeKey($key)));

        return self::proof($key, isVerified: false);
    }

    /**
     * The proof for the right code, which is then used up; null for any other.
     */
    public function check(string $mobile, string $code): ?string
    {
        $key = self::key($mobile);

        return Cache::lock(TenantCache::key(self::codeKey($key).':lock'), 5)->block(3, function () use ($key, $code): ?string {
            $sent = Cache::get(TenantCache::key(self::codeKey($key)));

            if (! is_array($sent) || $sent['expires'] <= now()->getTimestamp()) {
                return null;
            }

            if (hash_equals($sent['hash'], self::hash($key, $code))) {
                Cache::forget(TenantCache::key(self::codeKey($key)));

                return self::proof($key, isVerified: true);
            }

            $sent['tries'] + 1 >= self::MAX_TRIES
                ? Cache::forget(TenantCache::key(self::codeKey($key)))
                : Cache::put(TenantCache::key(self::codeKey($key)), [...$sent, 'tries' => $sent['tries'] + 1], now()->setTimestamp($sent['expires']));

            return null;
        });
    }

    /**
     * Whether the form may be taken with this number: it was verified, or could not be.
     */
    public function accepts(string $mobile, ?string $proof): bool
    {
        return ! $this->isAvailable() || self::read($mobile, $proof) !== null;
    }

    /**
     * When the number was verified, by what the form sent along.
     */
    public function verifiedAt(string $mobile, ?string $proof): ?CarbonImmutable
    {
        $read = self::read($mobile, $proof);

        return ($read['verified'] ?? false) ? CarbonImmutable::createFromTimestamp($read['at']) : null;
    }

    private function text(string $number, string $code): bool
    {
        if ($this->guard->active() && ! $this->guard->allowsPhone($number)) {
            return false;
        }

        $result = $this->providers->for(CommunicationChannel::Sms)?->send(new OutboundMessage(
            channel: CommunicationChannel::Sms,
            recipient: $number,
            body: "{$code} is your code for the ".Branding::tenantName().' information form. It works for '.self::CODE_MINUTES.' minutes. Do not share it with anyone.',
            reference: (string) Str::uuid(),
        ));

        if ($result?->accepted) {
            return true;
        }

        Log::warning('information_form.code_not_sent', ['error' => SensitiveDataRedactor::text((string) ($result?->error ?? 'no provider'))]);

        return false;
    }

    private static function proof(string $key, bool $isVerified): string
    {
        return Crypt::encryptString((string) json_encode(['for' => 'information-form-mobile', 'tenant' => TenantContext::current()->requireId(), 'mobile' => $key, 'verified' => $isVerified, 'at' => now()->getTimestamp()]));
    }

    /**
     * @return array{verified: bool, at: int}|null null for a proof that is missing, made up, too old or of another number
     */
    private static function read(string $mobile, ?string $proof): ?array
    {
        try {
            $read = blank($proof) ? null : json_decode(Crypt::decryptString($proof), true);
        } catch (DecryptException) {
            return null;
        }

        return is_array($read)
            && ($read['for'] ?? null) === 'information-form-mobile'
            && $read['tenant'] === TenantContext::current()->requireId()
            && $read['mobile'] === self::key($mobile)
            && $read['at'] >= now()->subDays(self::PROOF_DAYS)->getTimestamp() ? $read : null;
    }

    private static function hash(string $key, string $code): string
    {
        return hash_hmac('sha256', implode('|', ['information-form-mobile', TenantContext::current()->requireId(), $key, $code]), (string) config('app.key'));
    }

    private static function key(string $mobile): string
    {
        return (string) PhoneNumber::key($mobile);
    }

    private static function codeKey(string $key): string
    {
        return 'information-form-code:'.sha1($key);
    }
}
