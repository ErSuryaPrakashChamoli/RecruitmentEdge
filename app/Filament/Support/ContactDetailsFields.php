<?php

namespace App\Filament\Support;

use App\Enums\ActivityType;
use App\Models\Employee;
use App\Services\RecruiterContact;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;

/**
 * A person's own contact details and the apps their contact icons open: the same fields in My Profile and behind the
 * settings button beside a candidate's contact icons.
 */
class ContactDetailsFields
{
    /** Columns of the employee record. */
    public const array NAMES = [
        'contact_call_app', 'contact_mobile',
        'contact_whatsapp_app', 'contact_whatsapp',
        'contact_email_app', 'contact_email',
    ];

    /**
     * @return array<int, Component>
     */
    public static function make(): array
    {
        return [
            self::app('contact_call_app', 'Calls open in', ActivityType::Call)
                ->helperText('The code works with any mobile. The calling app needs your mobile linked to this computer first.'),
            MobileInput::make('contact_mobile')
                ->label('Work mobile')
                ->helperText('The phone you call candidates from.'),
            self::app('contact_whatsapp_app', 'WhatsApp opens in', ActivityType::WhatsApp),
            MobileInput::make('contact_whatsapp')
                ->label('WhatsApp number')
                ->helperText('Leave empty if it is the same as your work mobile. Sign in to WhatsApp with this number on the computer you use.'),
            self::app('contact_email_app', 'Emails open in', ActivityType::Email)
                ->helperText(fn (): string => app(RecruiterContact::class)->hasCompanyWebmail()
                    ? 'Stay signed in there in this browser.'
                    : 'Company webmail appears here once an administrator adds its link in Recruitment Configuration.'),
            TextInput::make('contact_email')
                ->label('Work email')
                ->email()
                ->maxLength(255)
                ->helperText('The address you are signed in with there.'),
        ];
    }

    /**
     * The saved details, with the usual app where none is chosen yet.
     *
     * @return array<string, mixed>
     */
    public static function state(Employee $employee): array
    {
        $contact = app(RecruiterContact::class);

        return [
            ...$employee->only(self::NAMES),
            'contact_call_app' => $contact->app($employee, ActivityType::Call)->value,
            'contact_whatsapp_app' => $contact->app($employee, ActivityType::WhatsApp)->value,
            'contact_email_app' => $contact->app($employee, ActivityType::Email)->value,
        ];
    }

    private static function app(string $name, string $label, ActivityType $channel): Select
    {
        return Select::make($name)
            ->label($label)
            ->options(fn (): array => app(RecruiterContact::class)->appOptions($channel))
            ->selectablePlaceholder(false)
            ->native(false)
            ->required()
            ->dehydrateStateUsing(fn (?string $state): ?string => $state === app(RecruiterContact::class)->usualApp($channel)->value ? null : $state);
    }
}
