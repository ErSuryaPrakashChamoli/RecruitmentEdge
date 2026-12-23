<?php

namespace App\Enums;

/**
 * What a recruiter can ask the asset team to have ready for a new joiner's first day (JoiningAssetRequest::items).
 * "Other" carries what it is in its details.
 */
enum JoinerAsset: string
{
    case Laptop = 'laptop';
    case Desktop = 'desktop';
    case Monitor = 'monitor';
    case Headset = 'headset';
    case MobilePhone = 'mobile_phone';
    case SimCard = 'sim_card';
    case EmailAccount = 'email_account';
    case SystemAccess = 'system_access';
    case IdCard = 'id_card';
    case AccessCard = 'access_card';
    case Seat = 'seat';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Laptop => 'Laptop',
            self::Desktop => 'Desktop computer',
            self::Monitor => 'Monitor',
            self::Headset => 'Headset',
            self::MobilePhone => 'Mobile phone',
            self::SimCard => 'SIM card',
            self::EmailAccount => 'Email account',
            self::SystemAccess => 'Software and system access',
            self::IdCard => 'ID card',
            self::AccessCard => 'Access card',
            self::Seat => 'Desk or seat',
            self::Other => 'Other',
        };
    }

    /**
     * The kind of asset, as the asset team groups what an employee holds.
     */
    public function category(): string
    {
        return match ($this) {
            self::Laptop, self::Desktop, self::Monitor, self::Headset => 'IT equipment',
            self::MobilePhone, self::SimCard => 'Phone',
            self::EmailAccount, self::SystemAccess => 'Accounts',
            self::IdCard, self::AccessCard => 'ID and access cards',
            self::Seat => 'Workspace',
            self::Other => 'Other',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $asset): array => [$asset->value => $asset->label()])->all();
    }
}
