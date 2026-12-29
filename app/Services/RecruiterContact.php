<?php

namespace App\Services;

use App\Enums\ActivityType;
use App\Enums\ContactApp;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\RecruitmentSetting;
use App\Models\User;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * How a person reaches a candidate from their own phone, WhatsApp and mailbox (owner, 2026-12-28). The links open the
 * apps of the device they are clicked on, so the call or message leaves from whatever account is signed in there; RMS
 * cannot choose it. Which app opens is each person's own choice (app()). What RMS adds is a ready message signed with the details the person saved in My Profile.
 *
 * Only those details are ever shown to a candidate: employees.mobile and email belong to HR and may be private.
 */
class RecruiterContact
{
    /**
     * The number or address the person said they use for this, or null. Without a WhatsApp number of its own it is the
     * work mobile.
     */
    public function ownAddress(User $user, ActivityType $channel): ?string
    {
        $employee = $user->employee;

        $address = match ($channel) {
            ActivityType::Call => $employee?->contact_mobile,
            ActivityType::WhatsApp => $employee?->contact_whatsapp ?: $employee?->contact_mobile,
            ActivityType::Email => $employee?->contact_email,
        };

        return filled($address) ? $address : null;
    }

    /**
     * The app the person chose for this channel, else the usual one: their own mobile for calls, and the company's
     * webmail for email where it is set up. A webmail an administrator has since removed no longer counts as chosen.
     */
    public function app(?Employee $employee, ActivityType $channel): ContactApp
    {
        $chosen = match ($channel) {
            ActivityType::Call => $employee?->contact_call_app,
            ActivityType::WhatsApp => $employee?->contact_whatsapp_app,
            ActivityType::Email => $employee?->contact_email_app,
        };

        if ($chosen !== null && ($chosen !== ContactApp::CompanyWebmail || $this->hasCompanyWebmail())) {
            return $chosen;
        }

        return $this->usualApp($channel);
    }

    /**
     * For whoever has not chosen another: kept as "nothing chosen", so a webmail set up later reaches them too.
     */
    public function usualApp(ActivityType $channel): ContactApp
    {
        return match ($channel) {
            ActivityType::Call => ContactApp::MobileScan,
            ActivityType::WhatsApp => ContactApp::WhatsAppAsk,
            ActivityType::Email => $this->hasCompanyWebmail() ? ContactApp::CompanyWebmail : ContactApp::MailProgram,
        };
    }

    /**
     * @return array<string, string>
     */
    public function appOptions(ActivityType $channel): array
    {
        $webmailName = (string) RecruitmentSetting::get('company_webmail_name', '');

        return collect(ContactApp::cases())
            ->filter(fn (ContactApp $app): bool => $app->channel() === $channel && ($app !== ContactApp::CompanyWebmail || $this->hasCompanyWebmail()))
            ->mapWithKeys(fn (ContactApp $app): array => [
                $app->value => $app->label().($app === ContactApp::CompanyWebmail && $webmailName !== '' ? " ({$webmailName})" : ''),
            ])
            ->all();
    }

    public function hasCompanyWebmail(): bool
    {
        return self::isWebmailLink($this->webmailLink());
    }

    /**
     * A web address with a place for the candidate's address: it becomes a link people click, so nothing but http(s).
     */
    public static function isWebmailLink(string $link): bool
    {
        return preg_match('~^https?://[^\s/{}]+/\S*\{to\}~i', $link) === 1;
    }

    /**
     * The number as a code that a mobile's camera reads and offers to dial, as an image address.
     */
    public function callCode(Candidate $candidate): string
    {
        return (new QRCode(new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'outputBase64' => true,
        ])))->render('tel:'.$this->fullNumber($candidate->mobile));
    }

    /**
     * The link that opens the chosen app; null when the candidate cannot be reached so. On a mobile the phone itself
     * calls, and WhatsApp's own link opens its app: the choices for those two are about computers.
     */
    public function url(ActivityType $channel, User $user, Candidate $candidate, ?CandidateApplication $application = null, bool $onMobile = false): ?string
    {
        return match ($channel) {
            ActivityType::Call => filled($candidate->mobile) ? 'tel:'.$candidate->mobile : null,
            ActivityType::WhatsApp => $this->whatsAppUrl($user, $candidate, $application, $onMobile),
            ActivityType::Email => filled($candidate->email) ? $this->mailUrl($user, $candidate, $application) : null,
        };
    }

    public function message(User $user, Candidate $candidate, ?CandidateApplication $application = null): string
    {
        $name = $this->nameOf($user);
        $company = Branding::tenantName();
        $position = $this->position($application);
        $mobile = $this->ownAddress($user, ActivityType::Call);
        $whatsApp = $this->ownAddress($user, ActivityType::WhatsApp);
        $email = $this->ownAddress($user, ActivityType::Email);

        $signature = array_filter([
            'Regards,',
            $name,
            $company,
            $mobile !== null ? 'Phone: '.$this->fullNumber($mobile) : null,
            $whatsApp !== null && $whatsApp !== $mobile ? 'WhatsApp: '.$this->fullNumber($whatsApp) : null,
            $email !== null ? "Email: {$email}" : null,
        ]);

        return "Hello {$candidate->full_name},\n\nThis is {$name} from {$company}".($position !== null ? ", about the {$position} position" : '').".\n\n".implode("\n", $signature);
    }

    private function whatsAppUrl(User $user, Candidate $candidate, ?CandidateApplication $application, bool $onMobile): ?string
    {
        $message = $this->message($user, $candidate, $application);
        $number = ltrim((string) PhoneNumber::international($candidate->mobile), '+');
        $query = "send?phone={$number}&text=".rawurlencode($message);

        return match (true) {
            $number === '' => null,
            $onMobile => $candidate->whatsAppUrl($message),
            default => match ($this->app($user->employee, ActivityType::WhatsApp)) {
                ContactApp::WhatsAppWeb => "https://web.whatsapp.com/{$query}",
                ContactApp::WhatsAppDesktop => "whatsapp://{$query}",
                default => $candidate->whatsAppUrl($message),
            },
        };
    }

    private function webmailLink(): string
    {
        return trim((string) RecruitmentSetting::get('company_webmail_link', ''));
    }

    private function mailUrl(User $user, Candidate $candidate, ?CandidateApplication $application): string
    {
        $position = $this->position($application);
        $subject = ($position !== null ? "{$position} position at " : 'Your profile with ').Branding::tenantName();
        $message = $this->message($user, $candidate, $application);
        $body = str_replace("\n", "\r\n", $message);
        $to = rawurlencode($candidate->email);
        $own = $this->ownAddress($user, ActivityType::Email);

        $webUrl = match ($this->app($user->employee, ActivityType::Email)) {
            // Zimbra, for one, decodes the whole address before splitting it, so an "&" would cut the message short.
            ContactApp::CompanyWebmail => strtr($this->webmailLink(), [
                '{to}' => $to,
                '{subject}' => rawurlencode(str_replace('&', 'and', $subject)),
                '{body}' => rawurlencode(str_replace('&', 'and', $message)),
            ]),
            ContactApp::Gmail => 'https://mail.google.com/mail/?'.($own !== null ? 'authuser='.rawurlencode($own).'&' : '')."view=cm&fs=1&to={$to}&su=".rawurlencode($subject).'&body='.rawurlencode($body),
            ContactApp::Outlook => "https://outlook.office.com/mail/deeplink/compose?to={$to}&subject=".rawurlencode($subject).'&body='.rawurlencode($body),
            default => null,
        };

        return $webUrl ?? 'mailto:'.str_replace('%40', '@', rawurlencode($candidate->email)).'?subject='.rawurlencode($subject).'&body='.rawurlencode($body);
    }

    private function position(?CandidateApplication $application): ?string
    {
        return $application?->requisition?->designation?->name;
    }

    private function nameOf(User $user): string
    {
        return $user->employee?->fullName() ?: $user->name;
    }

    /**
     * With the country code, so that a candidate abroad can use it as well.
     */
    private function fullNumber(string $number): string
    {
        return PhoneNumber::international($number) ?? $number;
    }
}
