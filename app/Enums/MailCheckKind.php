<?php

namespace App\Enums;

/**
 * A row of the email (SMTP) check: a check an administrator ran on the page, or an error the application ran into while
 * sending its own email.
 */
enum MailCheckKind: string
{
    case ConnectionTest = 'connection_test';
    case TestEmail = 'test_email';
    case DeliveryError = 'delivery_error';

    public function label(): string
    {
        return match ($this) {
            self::ConnectionTest => 'Connection test',
            self::TestEmail => 'Test email',
            self::DeliveryError => 'Mail error',
        };
    }
}
