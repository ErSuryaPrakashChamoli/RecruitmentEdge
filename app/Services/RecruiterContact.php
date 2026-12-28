<?php

namespace App\Services;

use App\Enums\ActivityType;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\User;

/**
 * How a person reaches a candidate from their own phone, WhatsApp and mailbox (owner, 2026-12-28). The links open the
 * apps of the device they are clicked on, so the call or message leaves from whatever account is signed in there; RMS
 * cannot choose it. What RMS adds is a ready message signed with the details the person saved in My Profile.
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
     * The link that opens the calling app, WhatsApp or the mail program; null when the candidate cannot be reached so.
     */
    public function url(ActivityType $channel, User $user, Candidate $candidate, ?CandidateApplication $application = null): ?string
    {
        return match ($channel) {
            ActivityType::Call => filled($candidate->mobile) ? 'tel:'.$candidate->mobile : null,
            ActivityType::WhatsApp => $candidate->whatsAppUrl($this->message($user, $candidate, $application)),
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

    private function mailUrl(User $user, Candidate $candidate, ?CandidateApplication $application): string
    {
        $position = $this->position($application);
        $subject = ($position !== null ? "{$position} position at " : 'Your profile with ').Branding::tenantName();
        $body = str_replace("\n", "\r\n", $this->message($user, $candidate, $application));

        return 'mailto:'.str_replace('%40', '@', rawurlencode($candidate->email)).'?subject='.rawurlencode($subject).'&body='.rawurlencode($body);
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
