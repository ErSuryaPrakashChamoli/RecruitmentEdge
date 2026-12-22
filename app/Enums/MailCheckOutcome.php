<?php

namespace App\Enums;

/**
 * What a check found. Redirected and NotSent come from the outbound guard outside production: the mail server was not
 * at fault, the install kept the email from the address it was meant for.
 */
enum MailCheckOutcome: string
{
    case Passed = 'passed';
    case Failed = 'failed';
    case Redirected = 'redirected';
    case NotSent = 'not_sent';

    public function label(): string
    {
        return match ($this) {
            self::Passed => 'Working',
            self::Failed => 'Error',
            self::Redirected => 'Sent to the test inbox',
            self::NotSent => 'Not sent',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Passed => 'success',
            self::Failed => 'danger',
            self::Redirected => 'info',
            self::NotSent => 'warning',
        };
    }
}
