<?php

namespace App\Listeners;

use App\Services\Communication\OutboundGuard;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Programme PB-016: the last gate before any email leaves — candidate messages, staff invitations,
 * password resets, alerts. Outside production (OutboundGuard) a message to anyone not allowed is
 * redirected to the test inbox (its original recipients kept in X-Outbound-Guard-Original-To) or,
 * with no test inbox configured, not sent. Only counts are logged, never addresses.
 */
class GuardOutboundMail
{
    public function __construct(private readonly OutboundGuard $guard) {}

    public function handle(MessageSending $event): bool
    {
        $message = $event->message;

        if (! $this->guard->active() || ! $message instanceof Email) {
            return true;
        }

        $recipients = [...$message->getTo(), ...$message->getCc(), ...$message->getBcc()];
        $blocked = array_values(array_filter($recipients, fn (Address $address): bool => ! $this->guard->allowsEmail($address->getAddress())));

        if ($blocked === []) {
            return true;
        }

        $redirect = $this->guard->redirectAddress();

        if ($redirect === null) {
            Log::notice('outbound.mail_suppressed', ['recipients' => count($blocked), 'environment' => app()->environment()]);

            return false;
        }

        $message->getHeaders()->addTextHeader('X-Outbound-Guard-Original-To', implode(', ', array_map(fn (Address $address): string => $address->getAddress(), $recipients)));
        $message->to($redirect)->cc()->bcc();
        Log::notice('outbound.mail_redirected', ['recipients' => count($blocked), 'environment' => app()->environment()]);

        return true;
    }
}
