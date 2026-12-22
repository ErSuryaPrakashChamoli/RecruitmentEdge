<?php

namespace App\Filament\Resources\Users;

use App\Models\User;
use App\Services\Identity\MfaService;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Support\Collection;
use WeakMap;

/**
 * Phase 8.4: a login's MFA status for display — Enabled, Pending (required but not enrolled yet),
 * Optional (not required, not set up).
 */
class MfaStatus
{
    public const string ENABLED = 'Enabled';

    public const string PENDING = 'Required — pending';

    public const string OPTIONAL = 'Not configured';

    public static function of(User $user): string
    {
        $mfa = app(MfaService::class);

        return match (true) {
            $mfa->isEnabledFor($user) => self::ENABLED,
            $mfa->isRequiredFor($user) => self::PENDING,
            default => self::OPTIONAL,
        };
    }

    /**
     * The same status for a row of a list. Whether MFA is required is looked up once for everybody on the page:
     * a person who also belongs to another tenant would otherwise cost queries of their own.
     */
    public static function inList(User $user, HasTable $list): string
    {
        /** @var WeakMap<object, array<int, bool>> $memo by the page of records, which a changed row replaces */
        static $memo = new WeakMap;

        $page = $list->getTableRecords();
        $required = $memo[$page] ??= app(MfaService::class)->requirementsOf(new Collection($page instanceof Collection ? $page->all() : $page->items()));

        return match (true) {
            ! array_key_exists($user->getKey(), $required), app(MfaService::class)->isEnabledFor($user) => self::of($user),
            $required[$user->getKey()] => self::PENDING,
            default => self::OPTIONAL,
        };
    }

    public static function color(string $status): string
    {
        return match ($status) {
            self::ENABLED => 'success',
            self::PENDING => 'warning',
            default => 'gray',
        };
    }
}
