<?php

namespace App\Filament\Auth;

use App\Http\Middleware\EnsurePlatformMfa;
use App\Models\User;
use App\Services\Identity\MfaService;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Facades\Filament;
use Livewire\Component;
use SensitiveParameter;

/**
 * Phase 8.4: Filament's authenticator-app MFA. Everybody may turn their authenticator off to change
 * to a new one, with the current password and a code (or a recovery code). Someone who must use MFA
 * is taken straight to set-up, and EnsureStaffMfa keeps every other page closed until they finish.
 */
class StaffAppAuthentication extends AppAuthentication
{
    public function getActions(): array
    {
        return collect(parent::getActions())
            ->map(fn (Action $action): Action => $action->getName() === 'disableAppAuthentication' && $this->mustSetUpAgain()
                ? $action
                    ->modalDescription('Your access requires two-factor authentication. After you turn this authenticator off, you set up the new one straight away; no other page opens until you do.')
                    ->after(fn (Component $livewire) => $livewire->redirect(Filament::getSetUpRequiredMultiFactorAuthenticationUrl()))
                : $action)
            ->all();
    }

    /**
     * Filament removes the secret here only from the "turn off" action, once the password and the
     * code have been checked.
     */
    public function saveSecret(HasAppAuthentication $user, #[SensitiveParameter] ?string $secret): void
    {
        if (blank($secret) && $user instanceof User) {
            app(MfaService::class)->allowingReplacement(fn () => parent::saveSecret($user, $secret));

            return;
        }

        parent::saveSecret($user, $secret);
    }

    /**
     * Whether the signed-in person cannot go on in this panel without an authenticator.
     */
    private function mustSetUpAgain(): bool
    {
        $user = Filament::auth()->user();
        $mfa = app(MfaService::class);

        return $user instanceof User && $mfa->isEnforced()
            && (Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationRequiredMiddlewareName() === EnsurePlatformMfa::class || $mfa->isRequiredFor($user));
    }
}
