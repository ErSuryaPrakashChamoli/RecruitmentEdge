<?php

namespace App\Filament\Support;

use App\Enums\ActivityType;
use App\Models\Employee;
use App\Services\RecruiterContact;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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
        'contact_whatsapp_message', 'contact_email_message',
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
            self::message('contact_whatsapp_message', 'My WhatsApp message', ActivityType::WhatsApp)
                ->helperText('RMS fills in '.implode(', ', RecruiterContact::PLACEHOLDERS).'.'),
            self::message('contact_email_message', 'My email message', ActivityType::Email)
                ->helperText('Empty a box to go back to the company\'s message.'),
        ];
    }

    /**
     * The saved details, with the usual app and the company's message where the person has none of their own.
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
            'contact_whatsapp_message' => $contact->wording($employee, ActivityType::WhatsApp),
            'contact_email_message' => $contact->wording($employee, ActivityType::Email),
        ];
    }

    /**
     * Unchanged, it is kept as "none of my own", so a later change of the company's message reaches the person too.
     */
    private static function message(string $name, string $label, ActivityType $channel): Textarea
    {
        return Textarea::make($name)
            ->label($label)
            ->rows(10)
            ->maxLength(1000)
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                $unknown = RecruiterContact::unknownPlaceholders((string) $value);

                if ($unknown !== []) {
                    $fail('RMS cannot fill in '.implode(', ', $unknown).'. Use only '.implode(', ', RecruiterContact::PLACEHOLDERS).'.');
                }
            })
            ->dehydrateStateUsing(function (?string $state) use ($channel): ?string {
                $own = trim(str_replace("\r\n", "\n", (string) $state));
                $company = str_replace("\r\n", "\n", app(RecruiterContact::class)->companyWording($channel));

                return $own === '' || $own === $company ? null : $own;
            });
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
