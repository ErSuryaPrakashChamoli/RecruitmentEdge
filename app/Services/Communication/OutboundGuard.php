<?php

namespace App\Services\Communication;

/**
 * Programme Phase 3 (PB-016, decision PD-07): outside production nothing reaches a real person by
 * default. With communications.outbound_guard.enabled (on unless APP_ENV is production):
 * - email goes only to allowed addresses (an exact address, or "@domain"); any other recipient is
 *   redirected to redirect_mail_to when set (the original recipients kept in a header), otherwise
 *   the message is not sent (GuardOutboundMail);
 * - SMS and WhatsApp go only to allowed numbers (digits compared, punctuation ignored);
 * - a candidate message that may not go out is Blocked with the reason (SendTimeGuard), never
 *   reported as sent or failed.
 * Production preflight refuses the guard switched on (candidates would receive nothing); staging
 * preflight refuses it switched off.
 */
class OutboundGuard
{
    public function active(): bool
    {
        return (bool) config('communications.outbound_guard.enabled', false);
    }

    public function allowsEmail(string $address): bool
    {
        $address = mb_strtolower(trim($address));

        foreach ((array) config('communications.outbound_guard.allow_emails', []) as $allowed) {
            $allowed = mb_strtolower(trim((string) $allowed));

            if ($allowed !== '' && ($address === $allowed || (str_starts_with($allowed, '@') && str_ends_with($address, $allowed)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The same number with or without its country code (one ends with the other), never a short
     * fragment: both sides need at least 8 digits.
     */
    public function allowsPhone(string $number): bool
    {
        $digits = preg_replace('/\D+/', '', $number) ?? '';

        foreach ((array) config('communications.outbound_guard.allow_phones', []) as $allowed) {
            $allowedDigits = preg_replace('/\D+/', '', (string) $allowed) ?? '';

            if (strlen($allowedDigits) >= 8 && strlen($digits) >= 8 && (str_ends_with($digits, $allowedDigits) || str_ends_with($allowedDigits, $digits))) {
                return true;
            }
        }

        return false;
    }

    public function redirectAddress(): ?string
    {
        $address = trim((string) config('communications.outbound_guard.redirect_mail_to', ''));

        return filter_var($address, FILTER_VALIDATE_EMAIL) === false ? null : $address;
    }
}
