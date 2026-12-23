<?php

namespace App\Enums;

/**
 * Where the assets asked for a new joiner stand (JoiningAssetRequest). The asset team answers Ready, or Not ready with
 * why and by when; a joining that will not happen revokes the request.
 */
enum AssetRequestStatus: string
{
    case Requested = 'requested';
    case NotReady = 'not_ready';
    case Ready = 'ready';
    case Revoked = 'revoked';

    public function label(): string
    {
        return match ($this) {
            self::Requested => 'Waiting for the asset team',
            self::NotReady => 'Not ready yet',
            self::Ready => 'Assets ready',
            self::Revoked => 'Revoked: not joining',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Requested => 'info',
            self::NotReady => 'warning',
            self::Ready => 'success',
            self::Revoked => 'gray',
        };
    }

    /**
     * Still waiting for the assets: the asset team may answer, and the joining is held until they are ready.
     */
    public function isWaiting(): bool
    {
        return in_array($this, [self::Requested, self::NotReady], true);
    }

    /**
     * @return list<string>
     */
    public static function waitingValues(): array
    {
        return [self::Requested->value, self::NotReady->value];
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $status): array => [$status->value => $status->label()])->all();
    }
}
