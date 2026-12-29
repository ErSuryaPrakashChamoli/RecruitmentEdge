<?php

namespace App\Enums;

/**
 * What opens when a person clicks a contact icon beside a candidate. Each person chooses for themselves, one per channel
 * (ContactDetailsFields); the company's own webmail is a link kept in Recruitment Configuration, never in the code.
 */
enum ContactApp: string
{
    case MobileScan = 'mobile_scan';
    case ComputerCalling = 'computer_calling';
    case WhatsAppAsk = 'whatsapp_ask';
    case WhatsAppWeb = 'whatsapp_web';
    case WhatsAppDesktop = 'whatsapp_desktop';
    case CompanyWebmail = 'company_webmail';
    case Gmail = 'gmail';
    case Outlook = 'outlook';
    case MailProgram = 'mail_program';

    public function channel(): ActivityType
    {
        return match ($this) {
            self::MobileScan, self::ComputerCalling => ActivityType::Call,
            self::WhatsAppAsk, self::WhatsAppWeb, self::WhatsAppDesktop => ActivityType::WhatsApp,
            self::CompanyWebmail, self::Gmail, self::Outlook, self::MailProgram => ActivityType::Email,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::MobileScan => 'My mobile: scan a code and it dials',
            self::ComputerCalling => 'Calling app on this computer (Phone Link, FaceTime, …)',
            self::WhatsAppAsk => 'Let WhatsApp ask each time',
            self::WhatsAppWeb => 'WhatsApp Web (in the browser)',
            self::WhatsAppDesktop => 'WhatsApp app on this computer',
            self::CompanyWebmail => 'Company webmail',
            self::Gmail => 'Gmail (in the browser)',
            self::Outlook => 'Outlook (in the browser)',
            self::MailProgram => 'Mail program on this computer',
        };
    }
}
