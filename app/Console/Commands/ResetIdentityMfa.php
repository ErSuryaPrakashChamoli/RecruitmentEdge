<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Identity\MfaService;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * A lost authenticator, cleared from the server when nobody who could reset it on screen can sign
 * in (the only CHRO lost the phone). The person is signed out everywhere and sets up a new
 * authenticator at their next sign-in; audited, with the reason, in every tenant they belong to.
 */
#[Signature('identity:reset-mfa
    {email : The identity\'s email address}
    {--reason= : Why (required)}')]
#[Description('Clear a staff identity\'s authenticator so they set up a new one at their next sign-in')]
class ResetIdentityMfa extends Command
{
    public function handle(MfaService $mfa): int
    {
        $user = User::query()->whereEmailIs((string) $this->argument('email'))->first();

        if ($user === null) {
            $this->error('No identity uses that address.');

            return self::FAILURE;
        }

        try {
            $cleared = $mfa->resetFromServer($user, (string) $this->option('reason'));
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (! $cleared) {
            $this->info('Identity #'.$user->id.' has no authenticator; nothing changed.');

            return self::SUCCESS;
        }

        $this->info('Identity #'.$user->id.': authenticator cleared and every session ended. They set up a new one at their next sign-in.');

        return self::SUCCESS;
    }
}
