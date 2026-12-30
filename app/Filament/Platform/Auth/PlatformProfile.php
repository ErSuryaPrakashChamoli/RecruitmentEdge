<?php

namespace App\Filament\Platform\Auth;

use App\Filament\Platform\Concerns\InteractsWithPlatform;
use App\Services\Platform\PlatformAuthorization;
use Filament\Auth\Pages\EditProfile;
use Filament\Schemas\Schema;

/**
 * SaaS-5: a platform operator's own account, opened from their name in the user menu — name, password and
 * the authenticator app with its recovery codes (Filament's multi-factor section, StaffAppAuthentication).
 * Every operator may open it, whatever their role. The e-mail address is the sign-in and is not changed here.
 */
class PlatformProfile extends EditProfile
{
    use InteractsWithPlatform;

    public static function canAccess(): bool
    {
        return app(PlatformAuthorization::class)->isOperator(self::signedIn());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getNameFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
            $this->getCurrentPasswordFormComponent(),
        ]);
    }
}
